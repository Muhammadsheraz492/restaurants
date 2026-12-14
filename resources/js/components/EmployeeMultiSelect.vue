<script setup>
import { computed, ref } from 'vue';
import { AlertTriangle, Check, Search, X } from 'lucide-vue-next';

/**
 * Pick several employees: search, select all / clear, a checkbox list, and the
 * picks as removable chips. `flagged` marks people the action would skip
 * (already clocked in, already have a record) without stopping them being picked.
 */
const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    employees: { type: Array, default: () => [] }, // { id, name, code?, position?, shift?, day_off? }
    flagged: { type: Array, default: () => [] },
    flagLabel: { type: String, default: 'Has record' },
    emptyText: { type: String, default: 'No employees found' },
});

const emit = defineEmits(['update:modelValue']);

const search = ref('');

const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    return q
        ? props.employees.filter((e) => `${e.name} ${e.code || ''}`.toLowerCase().includes(q))
        : props.employees;
});

const selected = computed(() => props.employees.filter((e) => props.modelValue.includes(e.id)));
const isSelected = (id) => props.modelValue.includes(id);
const isFlagged = (id) => props.flagged.includes(id);

function toggle(id) {
    emit('update:modelValue', isSelected(id) ? props.modelValue.filter((x) => x !== id) : [...props.modelValue, id]);
}

function selectAll() {
    emit('update:modelValue', [...new Set([...props.modelValue, ...filtered.value.map((e) => e.id)])]);
}

function clear() {
    emit('update:modelValue', []);
}

const initials = (name) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('');
</script>

<template>
    <div class="space-y-2">
        <div class="flex items-center justify-between">
            <label class="label !mb-0">Employees</label>
            <span class="text-xs text-muted-foreground">{{ modelValue.length }} of {{ employees.length }} selected</span>
        </div>

        <div class="overflow-hidden rounded-md border">
            <div class="flex items-center gap-2 border-b bg-muted/40 px-3 py-2">
                <Search class="size-4 shrink-0 text-muted-foreground" />
                <input v-model="search" type="text" placeholder="Search by name or code…" class="w-full bg-transparent text-sm outline-none placeholder:text-muted-foreground" />
            </div>
            <div class="flex items-center justify-end gap-3 border-b px-3 py-1.5">
                <button type="button" class="text-xs font-medium text-primary hover:underline" @click="selectAll">Select all</button>
                <button type="button" class="text-xs font-medium text-muted-foreground hover:underline" @click="clear">Clear</button>
            </div>
            <ul class="max-h-52 overflow-y-auto p-1">
                <li v-for="e in filtered" :key="e.id">
                    <button
                        type="button"
                        class="flex w-full items-center gap-3 rounded-sm px-2 py-1.5 text-left transition-colors hover:bg-muted"
                        :class="{ 'bg-muted/70': isSelected(e.id), 'opacity-60': isFlagged(e.id) }"
                        @click="toggle(e.id)"
                    >
                        <span
                            class="flex size-4 shrink-0 items-center justify-center rounded border"
                            :class="isSelected(e.id) ? 'border-primary bg-primary text-primary-foreground' : 'border-input'"
                        >
                            <Check v-if="isSelected(e.id)" class="size-3" />
                        </span>
                        <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary/10 text-[11px] font-semibold text-primary">{{ initials(e.name) }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-medium">{{ e.name }}</span>
                            <span class="block truncate text-xs text-muted-foreground">
                                {{ e.code }}<template v-if="e.shift"> · {{ e.shift }}</template><template v-else-if="e.day_off"> · Day off</template>
                            </span>
                        </span>
                        <span v-if="isFlagged(e.id)" class="badge-warning shrink-0 gap-1"><AlertTriangle class="size-3" /> {{ flagLabel }}</span>
                    </button>
                </li>
                <li v-if="!filtered.length" class="px-2 py-6 text-center text-sm text-muted-foreground">{{ emptyText }}</li>
            </ul>
        </div>

        <div v-if="selected.length" class="flex max-h-24 flex-wrap gap-1.5 overflow-y-auto">
            <span v-for="e in selected" :key="e.id" class="inline-flex items-center gap-1 rounded-full bg-muted py-0.5 pl-2.5 pr-1 text-xs font-medium">
                {{ e.name }}
                <button type="button" class="rounded-full p-0.5 hover:bg-foreground/10" :aria-label="`Remove ${e.name}`" @click="toggle(e.id)"><X class="size-3" /></button>
            </span>
        </div>
    </div>
</template>
