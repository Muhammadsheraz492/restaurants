<script setup>
import { ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import {
    Chart, LineController, LineElement, PointElement, LinearScale, CategoryScale, Filler, Tooltip, Legend,
} from 'chart.js';
import { chartPalette, seriesColors, useThemeVersion } from '@/lib/chartTheme';

Chart.register(LineController, LineElement, PointElement, LinearScale, CategoryScale, Filler, Tooltip, Legend);

/**
 * The smooth area line every "overview" card draws. The first series is the
 * theme's primary colour with a fading fill under it; later series take the
 * next theme colours. Colours are never passed in from a page — they come
 * from the appearance settings, so the chart matches the app around it.
 *
 * datasets: [{ label, data: number[], dashed?: boolean, fill?: boolean }]
 */
const props = defineProps({
    labels: { type: Array, default: () => [] },
    datasets: { type: Array, default: () => [] },
    // Formats a value for the axis and tooltip — pass the money formatter.
    format: { type: Function, default: (v) => String(v) },
    // A shorter form for the axis ("12k") when the full one is too wide.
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
        type: 'line',
        data: {
            labels: props.labels,
            datasets: props.datasets.map((d, i) => {
                const color = colors[i % colors.length];
                const gradient = ctx.createLinearGradient(0, 0, 0, props.height);
                gradient.addColorStop(0, color.startsWith('hsl(') ? color.replace(')', ' / 0.25)') : color + '40');
                gradient.addColorStop(1, color.startsWith('hsl(') ? color.replace(')', ' / 0)') : color + '00');

                return {
                    label: d.label,
                    data: d.data,
                    borderColor: color,
                    backgroundColor: d.fill === false ? 'transparent' : gradient,
                    borderWidth: d.dashed ? 1.5 : 2.5,
                    borderDash: d.dashed ? [4, 4] : [],
                    pointRadius: 0,
                    pointHoverRadius: 5,
                    pointHoverBackgroundColor: color,
                    pointHoverBorderColor: palette.card,
                    pointHoverBorderWidth: 2,
                    tension: 0.4,
                    fill: d.fill !== false && !d.dashed,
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
                    labels: { color: palette.muted, boxWidth: 10, boxHeight: 10, usePointStyle: true, padding: 16 },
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
                    ticks: { color: palette.muted, maxRotation: 0, autoSkip: true, maxTicksLimit: 8, font: { size: 11 } },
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
