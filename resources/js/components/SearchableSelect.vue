<script setup>
import { ref, computed, nextTick, onMounted, onUnmounted } from 'vue';
import { Check, ChevronDown, Search, X } from 'lucide-vue-next';
import { useAnchoredPanel } from '@/composables/useAnchoredPanel';

const props = defineProps({
    modelValue: { type: [String, Number, null], default: '' },
    options: { type: Array, default: () => [] },
    placeholder: { type: String, default: 'Select…' },
    anyLabel: { type: String, default: 'All' },
    clearable: { type: Boolean, default: true },
    disabled: { type: Boolean, default: false },
    searchAfter: { type: Number, default: 8 },
    // A lucide component drawn at the left of the box, so a row of selects
    // reads as "zone", "rider", "table" at a glance instead of three blanks.
    icon: { type: [Object, Function], default: null },
    // Show the chosen option's hint beside its label in the box — a zone's
    // fee, a rider's current runs — so the answer is visible without opening
    // the list again.
    showHint: { type: Boolean, default: false },
    // A required choice that has not been made yet.
    invalid: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'change', 'open']);

// The list is drawn on <body> and pinned here, so a select inside a table is
// neither clipped by the scroll box nor painted under a sticky header.
const { anchor: root, panel, open, style, show, hide, contains } = useAnchoredPanel();
const query = ref('');
const input = ref(null);
const activeIndex = ref(0);

const searchable = computed(() => props.options.length >= props.searchAfter);

const filtered = computed(() => {
    const q = query.value.trim().toLowerCase();
    if (!q) return props.options;

    return props.options.filter((o) => String(o.label ?? '').toLowerCase().includes(q));
});

const selected = computed(() =>
    // Loose compare: a select's value arrives from the DOM as a string even
    // when the option's own value is a number.
    props.options.find((o) => String(o.value) === String(props.modelValue)) || null,
);

const hasValue = computed(() => props.modelValue !== '' && props.modelValue !== null && props.modelValue !== undefined);

async function toggle() {
    if (props.disabled) return;

    if (open.value) {
        hide();
        return;
    }

    query.value = '';
    activeIndex.value = Math.max(0, filtered.value.findIndex((o) => String(o.value) === String(props.modelValue)));

    await show();
    emit('open');
    await nextTick();
    input.value?.focus();
}

function pick(value) {
    emit('update:modelValue', value);
    emit('change', value);
    hide();
}

/** Arrow keys move the highlight; Enter takes it; Escape backs out. */
function onKey(e) {
    if (!open.value) return;

    if (e.key === 'Escape') {
        e.preventDefault();
        hide();

        return;
    }

    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        const step = e.key === 'ArrowDown' ? 1 : -1;
        const count = filtered.value.length;
        if (count) activeIndex.value = (activeIndex.value + step + count) % count;

        return;
    }

    if (e.key === 'Enter') {
        e.preventDefault();
        const option = filtered.value[activeIndex.value];
        if (option) pick(option.value);
    }
}

function onClickOutside(e) {
    // contains() answers for the teleported list too — without it every click
    // on an option would read as a click outside and close before it landed.
    if (open.value && !contains(e.target)) hide();
}

onMounted(() => document.addEventListener('mousedown', onClickOutside));
onUnmounted(() => document.removeEventListener('mousedown', onClickOutside));
</script>

<template>
    <div ref="root" class="relative" @keydown="onKey">
        <button
            type="button"
            class="input flex items-center justify-between gap-2 text-left"
            :class="[
                open ? 'ring-1 ring-ring' : '',
                disabled ? 'cursor-not-allowed opacity-50' : '',
                invalid && !hasValue ? '!border-destructive/60 ring-1 ring-destructive/30' : '',
            ]"
            :disabled="disabled"
            @click="toggle"
        >
            <span class="flex min-w-0 items-center gap-2">
                <component
                    :is="icon"
                    v-if="icon"
                    class="size-4 shrink-0"
                    :class="invalid && !hasValue ? 'text-destructive' : hasValue ? 'text-primary' : 'text-muted-foreground'"
                />
                <span class="truncate" :class="hasValue ? 'text-foreground' : 'text-muted-foreground'">
                    {{ selected ? selected.label : (hasValue ? modelValue : placeholder) }}
                </span>
                <span
                    v-if="showHint && selected?.hint"
                    class="shrink-0 text-xs text-muted-foreground"
                >· {{ selected.hint }}</span>
            </span>
            <ChevronDown class="size-4 shrink-0 opacity-50 transition-transform" :class="open ? 'rotate-180' : ''" />
        </button>

        <teleport to="body">
        <div
            v-if="open"
            ref="panel"
            data-anchored-panel
            :style="style"
            class="min-w-56 overflow-auto rounded-md border bg-card shadow-lg"
            @keydown="onKey"
        >
            <div v-if="searchable" class="border-b p-2">
                <div class="relative">
                    <Search class="pointer-events-none absolute left-2 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        ref="input"
                        v-model="query"
                        type="text"
                        class="input h-8 pl-8 pr-8"
                        placeholder="Search…"
                        @click.stop
                    />
                    <button
                        v-if="query"
                        type="button"
                        class="absolute right-2 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                        @click.stop="query = ''"
                    >
                        <X class="size-4" />
                    </button>
                </div>
            </div>

            <div class="max-h-64 overflow-y-auto py-1">
                <button
                    v-if="clearable && !query"
                    type="button"
                    class="menu-item justify-between rounded-none px-3"
                    :class="!hasValue ? 'bg-accent/50' : ''"
                    @click="pick('')"
                >
                    <span class="text-muted-foreground">{{ anyLabel }}</span>
                    <Check v-if="!hasValue" class="size-4 shrink-0 text-primary" />
                </button>

                <button
                    v-for="(option, i) in filtered"
                    :key="option.value"
                    type="button"
                    class="menu-item justify-between rounded-none px-3"
                    :class="i === activeIndex ? 'bg-accent text-accent-foreground' : ''"
                    @click="pick(option.value)"
                    @mouseenter="activeIndex = i"
                >
                    <span class="min-w-0 truncate">{{ option.label }}</span>
                    <span class="flex shrink-0 items-center gap-2">
                        <span v-if="option.hint" class="text-xs text-muted-foreground">{{ option.hint }}</span>
                        <Check v-if="String(option.value) === String(modelValue)" class="size-4 text-primary" />
                    </span>
                </button>

                <p v-if="!filtered.length" class="px-3 py-6 text-center text-sm text-muted-foreground">
                    Nothing matches “{{ query }}”.
                </p>
            </div>
        </div>
        </teleport>
    </div>
</template>
