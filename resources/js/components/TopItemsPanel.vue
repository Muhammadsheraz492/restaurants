<script setup>
import { computed } from 'vue';
import { useMoney } from '@/composables/useMoney';
import { UtensilsCrossed } from 'lucide-vue-next';

/**
 * What actually sold today, best first.
 *
 * A ranked list with a proportion bar rather than a chart: the reader wants the
 * NAMES in order, and the magnitude is a supporting detail. Eight bars in a pie
 * or a second axis would bury the one thing being asked for.
 *
 * The bar is scaled against the best seller, not against the total — the
 * question is "what is the kitchen spending its day on", and against a total
 * every bar in a broad menu collapses to a sliver.
 */
const props = defineProps({
    // [{ name, sold, orders, revenue }]
    items: { type: Array, default: () => [] },
    // The API headline covers all sold units, while the compact list only
    // renders the leading three rows.
    totalSold: { type: Number, default: null },
    loading: { type: Boolean, default: false },
});

const { format } = useMoney();

const totalSold = computed(() => props.totalSold ?? props.items.reduce((n, i) => n + Number(i.sold || 0), 0));

// A single-variant item is stored as "Water (Water)" — say it once.
const displayName = (name) => String(name ?? '').replace(/^(.+) \(\1\)$/, '$1');
const plural = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;
</script>

<template>
    <div class="dashboard-list-card card flex h-full min-w-0 flex-col">
        <div class="mb-3 flex items-start justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold tracking-tight text-foreground">Top dishes</h2>
                <p class="text-sm text-muted-foreground">
                    Best sellers today<template v-if="totalSold"> · {{ totalSold }} sold</template>
                </p>
            </div>
        </div>

        <p v-if="loading" class="grid flex-1 place-items-center text-sm text-muted-foreground">Loading…</p>

        <div v-else-if="!items.length" class="grid flex-1 place-items-center text-center">
            <div class="text-muted-foreground">
                <UtensilsCrossed class="mx-auto mb-2 size-8 text-muted-foreground/30" />
                <p class="text-sm">Nothing has been sold yet today.</p>
            </div>
        </div>

        <ol v-else class="dashboard-dish-list flex-1 divide-y divide-border/70">
            <li v-for="(item, i) in items.slice(0, 3)" :key="`${item.name}-${i}`" class="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0">
                <img
                    v-if="item.image_url"
                    :src="item.image_url"
                    :alt="displayName(item.name)"
                    class="dashboard-food-thumb size-11 shrink-0 rounded-lg object-cover"
                    loading="lazy"
                />
                <span v-else class="dashboard-food-thumb dashboard-food-fallback grid size-11 shrink-0 place-items-center rounded-lg">
                    <UtensilsCrossed class="size-5" />
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-medium text-foreground" :title="displayName(item.name)">{{ displayName(item.name) }}</span>
                    <span class="mt-1 block text-xs text-muted-foreground"><template v-if="item.orders">In {{ plural(item.orders, 'order') }} · </template>{{ format(item.revenue) }}</span>
                </span>
                <span class="shrink-0 text-right text-sm font-semibold tabular-nums text-foreground">
                    {{ item.sold }}
                    <span class="block text-[10px] font-normal uppercase tracking-wide text-muted-foreground">sold</span>
                </span>
            </li>
        </ol>
    </div>
</template>
