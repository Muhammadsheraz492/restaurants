<script setup>
import { computed } from 'vue';
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';
import SearchableSelect from '@/components/SearchableSelect.vue';

/**
 * The pagination bar under a table.
 *
 * Shows the range in words ("Showing 26 to 50 of 312 suppliers") next to the
 * page buttons, because "page 2 of 13" alone never answers the question people
 * actually have, which is how much there is.
 *
 * Long runs collapse to first / neighbours / last with an ellipsis, so a
 * hundred pages still fit on one line.
 */
const props = defineProps({
    page: { type: Number, required: true },
    lastPage: { type: Number, required: true },
    total: { type: Number, required: true },
    perPage: { type: Number, default: 25 },
    // Plural noun for the count — "suppliers", "orders", "deliveries".
    itemLabel: { type: String, default: 'rows' },
    // Offer a page-size control. Off for short embedded tables.
    pageSizes: { type: Array, default: () => [25, 50, 100] },
});

const emit = defineEmits(['update:page', 'update:perPage']);

const sizeOptions = computed(() => props.pageSizes.map((size) => ({ value: size, label: `${size} per page` })));

const from = computed(() => (props.total === 0 ? 0 : (props.page - 1) * props.perPage + 1));
const to = computed(() => Math.min(props.page * props.perPage, props.total));

/** first … current-1, current, current+1 … last */
const pages = computed(() => {
    const out = [];

    for (let i = 1; i <= props.lastPage; i++) {
        const near = i >= props.page - 1 && i <= props.page + 1;

        if (i === 1 || i === props.lastPage || near) {
            out.push(i);
        } else if (out[out.length - 1] !== '…') {
            out.push('…');
        }
    }

    return out;
});

function go(page) {
    if (page < 1 || page > props.lastPage || page === props.page) return;

    emit('update:page', page);
}
</script>

<template>
    <div class="flex flex-col gap-3 border-t px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex flex-wrap items-center gap-3">
            <p class="text-sm text-muted-foreground">
                <template v-if="total">Showing {{ from }}–{{ to }} of {{ total }} {{ itemLabel }}</template>
                <template v-else>No {{ itemLabel }}</template>
            </p>

            <SearchableSelect
                v-if="pageSizes.length && total > pageSizes[0]"
                :model-value="perPage"
                :options="sizeOptions"
                :clearable="false"
                class="w-36 [&>button]:!h-8"
                @update:model-value="emit('update:perPage', Number($event))"
            />
        </div>

        <div v-if="lastPage > 1" class="flex items-center gap-1">
            <button class="btn-outline h-8 w-8 !px-0" :disabled="page === 1" @click="go(page - 1)">
                <ChevronLeft class="size-4" />
            </button>

            <template v-for="(p, i) in pages" :key="`${p}-${i}`">
                <button
                    v-if="p !== '…'"
                    class="h-8 min-w-8 rounded-md px-2 text-sm font-medium transition-colors"
                    :class="p === page
                        ? 'bg-primary text-primary-foreground'
                        : 'border border-input bg-background hover:bg-accent hover:text-accent-foreground'"
                    @click="go(p)"
                >
                    {{ p }}
                </button>
                <span v-else class="px-1 text-sm text-muted-foreground">…</span>
            </template>

            <button class="btn-outline h-8 w-8 !px-0" :disabled="page === lastPage" @click="go(page + 1)">
                <ChevronRight class="size-4" />
            </button>
        </div>
    </div>
</template>
