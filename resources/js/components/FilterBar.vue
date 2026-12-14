<script setup>
import { computed, ref, onBeforeUnmount, onMounted } from 'vue';
import { Search, X, SlidersHorizontal } from 'lucide-vue-next';
import SearchableSelect from '@/components/SearchableSelect.vue';
import DatePicker from '@/components/DatePicker.vue';
import { readableDate, registerExporter, unregisterExporter } from '@/lib/reportExport';


const props = defineProps({
    modelValue: { type: Object, required: true },
    fields: { type: Array, required: true },
    // Typing pause before a search field fires. Other fields fire immediately.
    debounce: { type: Number, default: 300 },
    // Collapse the non-search fields behind a "Filters" button on small
    // screens, so a phone shows the search box and nothing else.
    collapsible: { type: Boolean, default: true },
    // Optional stacked labels for report filters.
    labelPosition: { type: String, default: 'top' },
    clearClass: {
        type: String,
        default: 'inline-flex h-8 w-full items-center justify-center gap-1.5 rounded-md px-3 text-sm font-medium text-muted-foreground transition-colors hover:text-destructive sm:w-auto',
    },
});

const emit = defineEmits(['update:modelValue', 'change']);

const searchFields = computed(() => props.fields.filter((f) => f.type === 'search'));
const otherFields = computed(() => props.fields.filter((f) => f.type !== 'search'));

/** A field counts as active when it holds something other than its default. */
function isSet(field) {
    const value = props.modelValue[field.key];

    return value !== undefined && value !== null && value !== '' && value !== false;
}

const activeCount = computed(() => props.fields.filter(isSet).length);

const showAdvanced = ref(false);
const panelOpen = computed(() => !props.collapsible || showAdvanced.value);

let timer = null;
const root = ref(null);
onBeforeUnmount(() => {
    clearTimeout(timer);
    unregisterExporter(root.value);
});
function exportFilters() {
    const value = (field) => props.modelValue[field.key];
    const from = props.fields.find((f) => f.key === 'from' && f.type === 'date');
    const to = props.fields.find((f) => f.key === 'to' && f.type === 'date');
    const printed = [];

    if (from || to) {
        const start = from ? readableDate(value(from)) : '';
        const end = to ? readableDate(value(to)) : '';
        printed.push({ label: 'Period', value: `${start || 'Any date'} - ${end || 'Any date'}` });
    }

    for (const field of props.fields) {
        if (field === from || field === to || !isSet(field)) continue;

        const label = field.label || (field.type === 'search' ? 'Search' : field.key);
        if (field.type === 'date') {
            printed.push({ label, value: readableDate(value(field)) });
        } else if (field.type === 'select') {
            const option = (field.options || []).find((item) => String(item.value) === String(value(field)));
            printed.push({ label, value: option?.label ?? String(value(field)) });
        } else if (field.type === 'toggle') {
            printed.push({ label, value: 'Yes' });
        } else {
            printed.push({ label, value: String(value(field)) });
        }
    }

    return printed;
}

onMounted(() => registerExporter(root.value, { filters: exportFilters }));

function set(field, value) {
    emit('update:modelValue', { ...props.modelValue, [field.key]: value });

    // Only a free-text box needs the pause; picking from a dropdown is a
    // deliberate act and should feel immediate.
    if (field.type === 'search') {
        clearTimeout(timer);
        timer = setTimeout(() => emit('change'), props.debounce);

        return;
    }

    emit('change');
}

function clearAll() {
    const cleared = {};
    props.fields.forEach((f) => {
        cleared[f.key] = f.type === 'toggle' ? false : '';
    });

    // Drop any pending debounce, or the search term the user just cleared
    // fires again a moment later and re-filters the list.
    clearTimeout(timer);
    emit('update:modelValue', { ...props.modelValue, ...cleared });
    emit('change');
}
</script>

<template>
    <div ref="root" class="mb-3 space-y-2" data-export-filters>
        <div class="flex flex-wrap items-end gap-2">
            <div v-for="field in searchFields" :key="field.key" class="relative min-w-0 flex-1 sm:min-w-56 sm:max-w-xs">
                <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                <input
                    :value="modelValue[field.key] ?? ''"
                    type="search"
                    class="input pl-9"
                    :placeholder="field.placeholder || 'Search…'"
                    @input="set(field, $event.target.value)"
                />
            </div>

            <button
                v-if="collapsible && otherFields.length"
                class="btn-outline min-w-0 flex-1 justify-center sm:hidden"
                :class="searchFields.length ? 'max-w-32' : ''"
                type="button"
                :aria-expanded="panelOpen"
                @click="showAdvanced = !showAdvanced"
            >
                <SlidersHorizontal class="size-4" />
                Filters
                <span v-if="activeCount" class="tab-count">{{ activeCount }}</span>
            </button>

            <div
                v-if="otherFields.length"
                class="w-full flex-wrap items-end gap-2 rounded-lg border border-border bg-muted/20 p-2 sm:contents"
                :class="collapsible && !panelOpen ? 'hidden sm:contents' : 'flex'"
            >
                <template v-for="field in otherFields" :key="field.key">
                    <div
                        class="flex w-full gap-2 sm:w-auto"
                        :class="labelPosition === 'top' ? 'flex-col items-stretch sm:items-start' : 'items-center'"
                    >
                        <label v-if="field.label && (field.type === 'date' || labelPosition === 'top')" class="text-xs font-medium text-muted-foreground">
                            {{ field.label }}
                        </label>

                        <SearchableSelect
                            v-if="field.type === 'select'"
                            class="w-full sm:w-44"
                            :model-value="modelValue[field.key] ?? ''"
                            :options="field.options"
                            :any-label="field.any || `All ${(field.label || '').toLowerCase()}`"
                            :placeholder="field.any || field.label"
                            @update:model-value="set(field, $event)"
                        />

                        <DatePicker
                            v-else-if="field.type === 'date'"
                            class="w-full sm:w-48"
                            :model-value="modelValue[field.key] ?? ''"
                            :placeholder="field.placeholder || field.label || 'Any date'"
                            :min="field.min || ''"
                            :max="field.max || ''"
                            @update:model-value="set(field, $event)"
                        />

                        <button
                            v-else-if="field.type === 'toggle'"
                            type="button"
                            class="tab w-full justify-center sm:w-auto"
                            :class="modelValue[field.key] ? 'tab-active' : 'border border-input'"
                            @click="set(field, !modelValue[field.key])"
                        >
                            {{ field.label }}
                        </button>
                    </div>
                </template>

                <div v-if="$slots.actions" class="flex items-center justify-end gap-2">
                    <slot name="actions" />
                </div>
            </div>

            <button v-if="activeCount" :class="[clearClass, labelPosition === 'top' ? 'sm:self-end' : '']" type="button" title="Clear filters" @click="clearAll">
                <X class="size-4" />
                <span>Clear filters</span>
            </button>
        </div>
    </div>
</template>
