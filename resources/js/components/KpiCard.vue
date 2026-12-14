<script setup>
import { computed } from 'vue';
import { useMoney } from '@/composables/useMoney';
import { TrendingDown, TrendingUp, Minus } from 'lucide-vue-next';

/**
 * One headline figure, dual-shape (icon tile vs compact), now sharing
 * KpiCard's gradient/glow/sheen visual system. money/percent/to/loading
 * behavior unchanged — new stuff (gradient, color, trend, animate) opt-in.
 */
const props = defineProps({
    label: { type: String, required: true },
    value: { type: [String, Number], default: 0 },
    sub: { type: String, default: '' },
    icon: { type: [Object, Function], default: null },
    tone: {
        type: String,
        default: 'primary',
        validator: (v) =>
            ['primary', 'brand', 'success', 'warning', 'danger', 'info', 'muted'].includes(v),
    },
    money: { type: Boolean, default: false },
    percent: { type: Boolean, default: false },
    emphasise: { type: Boolean, default: false },
    to: { type: [String, Object], default: null },
    loading: { type: Boolean, default: false },
    gradient: { type: Boolean, default: true },
    color: { type: String, default: undefined },
    trend: { type: Object, default: null }, // { direction: 'up'|'down'|'flat', label }
    animate: { type: Boolean, default: false },
    animationDelay: { type: [Number, String], default: 0 },
    // Keep the shared dashboard/report density compact. A larger card can
    // still opt out explicitly with :compact="false".
    compact: { type: Boolean, default: true },
});

const { format } = useMoney();

const display = computed(() => {
    if (props.loading) return '—';
    if (props.money) return format(props.value);
    if (props.percent) return `${Number(props.value || 0).toFixed(1)}%`;
    if (typeof props.value === 'number') return props.value.toLocaleString('en-PK');
    return props.value ?? '—';
});

const TONE_TILE = {
    primary: 'bg-primary/10 text-primary',
    brand: 'bg-brand/10 text-brand',
    success: 'bg-emerald-100 text-emerald-700',
    warning: 'bg-amber-100 text-amber-700',
    danger: 'bg-destructive/10 text-destructive',
    info: 'bg-sky-100 text-sky-700',
    muted: 'bg-muted text-muted-foreground',
};
const TONE_TEXT = {
    primary: 'text-foreground',
    brand: 'text-brand',
    success: 'text-emerald-600',
    warning: 'text-amber-600',
    danger: 'text-destructive',
    info: 'text-sky-600',
    muted: 'text-muted-foreground',
};
const tile = computed(() => TONE_TILE[props.tone] || TONE_TILE.primary);
const valueClass = computed(() =>
    props.emphasise ? TONE_TEXT[props.tone] || TONE_TEXT.primary : 'text-foreground',
);

const TONE_HEX = {
    primary: '#f2542d',
    brand: '#0ea5e9',
    success: '#10b981',
    warning: '#f59e0b',
    danger: '#ef4444',
    info: '#0284c7',
    muted: '#64748b',
};

function hexToRgb(hex) {
    let v = hex.replace('#', '').trim();
    if (v.length === 3) v = v.split('').map((c) => c + c).join('');
    const int = Number.parseInt(v, 16);
    if (Number.isNaN(int) || v.length !== 6) return { r: 124, g: 58, b: 237 };
    return { r: (int >> 16) & 255, g: (int >> 8) & 255, b: int & 255 };
}
function toHex(r, g, b) {
    const c = (n) => Math.round(Math.min(255, Math.max(0, n))).toString(16).padStart(2, '0');
    return `#${c(r)}${c(g)}${c(b)}`;
}
function mixHex(a, b, w) {
    const ca = hexToRgb(a), cb = hexToRgb(b);
    w = Math.min(1, Math.max(0, w));
    return toHex(ca.r + (cb.r - ca.r) * w, ca.g + (cb.g - ca.g) * w, ca.b + (cb.b - ca.b) * w);
}
function luminanceOf(hex) {
    const { r, g, b } = hexToRgb(hex);
    const lin = (c) => { const s = c / 255; return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4); };
    return 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);
}
/** WCAG contrast of white text on this colour. */
function contrastWithWhite(hex) {
    return 1.05 / (luminanceOf(hex) + 0.05);
}
/**
 * The tile's lighter stop, darkened only as far as it takes for the 12px white
 * labels to reach WCAG AA (4.5:1) — amber and green tiles were near 2:1.
 */
function readableStop(hex) {
    let shade = hex;
    for (let w = 0.05; contrastWithWhite(shade) < 4.6 && w <= 0.8; w += 0.05) {
        shade = mixHex(hex, '#000000', w);
    }
    return shade;
}
const useGradient = computed(() => props.gradient);
const gradientColor = computed(() => props.color ?? TONE_HEX[props.tone] ?? TONE_HEX.primary);

const gradientStyle = computed(() => {
    if (!useGradient.value) return {};
    const from = readableStop(gradientColor.value);
    const to = mixHex(from, '#000000', 0.3);
    return {
        backgroundImage: `linear-gradient(135deg, ${from} 0%, ${to} 100%)`,
        color: '#ffffff',
        '--kpi-color': from,
        ...(props.animate ? { animationDelay: `${props.animationDelay ?? 0}ms` } : {}),
    };
});

const trendIcon = computed(() => {
    switch (props.trend?.direction) {
        case 'up': return TrendingUp;
        case 'down': return TrendingDown;
        default: return Minus;
    }
});
const trendClass = computed(() => {
    if (useGradient.value) return 'bg-white/25 backdrop-blur-sm';
    switch (props.trend?.direction) {
        case 'up': return 'bg-emerald-100 text-emerald-700';
        case 'down': return 'bg-rose-100 text-rose-700';
        default: return 'bg-muted text-muted-foreground';
    }
});
</script>

<template>
    <component
        :is="to ? 'router-link' : 'div'"
        :to="to || undefined"
        :style="gradientStyle"
        class="card group relative flex h-full min-w-0 items-center overflow-hidden rounded-2xl border-0 transition-all duration-300"
        :class="[
            compact ? '!p-2.5 sm:!p-3' : '',
            to && !useGradient ? 'hover:bg-muted/40' : '',
            useGradient ? 'kpi-card-glow border-0' : 'hover:-translate-y-1 hover:shadow-lg',
            animate ? 'kpi-card-in' : '',
        ]"
    >
        <span v-if="useGradient" aria-hidden="true" class="pointer-events-none absolute inset-0 overflow-hidden">
            <span class="kpi-sheen" />
        </span>

        <div v-if="icon" class="relative flex w-full min-w-0 items-center" :class="compact ? 'gap-2' : 'gap-0 sm:gap-4'">
            <div
                class="hidden shrink-0 items-center justify-center transition-transform duration-300 group-hover:scale-110 sm:flex"
                :class="[
                    compact ? 'size-8 rounded-lg' : 'size-12 rounded-xl',
                    useGradient ? 'bg-white/15 ring-1 ring-white/25' : tile,
                ]"
            >
                <component :is="icon" :class="compact ? 'size-4' : 'size-6'" />
            </div>
            <div class="min-w-0 flex-1">
                <p class="kpi-card-label font-medium" :class="[compact ? 'text-xs' : 'text-sm', useGradient ? '' : 'text-muted-foreground']">
                    {{ label }}
                </p>
                <p
                    class="kpi-card-value font-bold tabular-nums"
                    :class="[
                        compact ? 'kpi-card-value-compact' : 'kpi-card-value-emphasis',
                        useGradient ? undefined : valueClass,
                        loading ? 'animate-pulse text-muted-foreground' : '',
                    ]"
                >
                    {{ display }}
                </p>
                <div v-if="sub || trend" class="kpi-card-support mt-1 flex items-center gap-1.5">
                    <p v-if="sub" class="kpi-card-support-text text-xs" :class="useGradient ? '' : 'text-muted-foreground'">
                        {{ sub }}
                    </p>
                    <span
                        v-if="trend"
                        class="kpi-card-trend inline-flex items-center gap-0.5 rounded-full px-1.5 py-0.5 text-[11px] font-semibold"
                        :class="trendClass"
                    >
                        <component :is="trendIcon" class="size-3" />
                        {{ trend.label }}
                    </span>
                </div>
            </div>
        </div>

        <div v-else class="relative w-full min-w-0">
            <p class="kpi-card-label text-xs uppercase tracking-wide" :class="useGradient ? '' : 'text-muted-foreground'">
                {{ label }}
            </p>
            <p
                class="kpi-card-value kpi-card-value-emphasis mt-1 font-bold tabular-nums"
                :class="[useGradient ? undefined : valueClass, loading ? 'animate-pulse text-muted-foreground' : '']"
            >
                {{ display }}
            </p>
            <div v-if="sub || trend" class="kpi-card-support mt-1 flex items-center gap-1.5">
                <p v-if="sub" class="kpi-card-support-text text-xs" :class="useGradient ? '' : 'text-muted-foreground'">
                    {{ sub }}
                </p>
                <span
                    v-if="trend"
                    class="kpi-card-trend inline-flex items-center gap-0.5 rounded-full px-1.5 py-0.5 text-[11px] font-semibold"
                    :class="trendClass"
                >
                    <component :is="trendIcon" class="size-3" />
                    {{ trend.label }}
                </span>
            </div>
        </div>
    </component>
</template>
