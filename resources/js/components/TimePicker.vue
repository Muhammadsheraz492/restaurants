<script setup>
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue';
import { Clock, X } from 'lucide-vue-next';
import { useAnchoredPanel } from '@/composables/useAnchoredPanel';

/**
 * A time field to sit beside DatePicker. The value is "HH:MM" (24-hour, what
 * the API and <input type="time"> both speak); the button shows "6:30 pm".
 *
 * The panel is two lists — hours, then every minute (or a given step) — because
 * the browser's own time control is a different widget on every platform and
 * a keyboard-only one on desktop Firefox. Both lists scroll the chosen entry
 * into view on open, so a 9-to-5 shift is two taps.
 */
const props = defineProps({
    modelValue: { type: [String, null], default: '' },
    placeholder: { type: String, default: 'Pick a time' },
    disabled: { type: Boolean, default: false },
    clearable: { type: Boolean, default: true },
    // Minutes between entries in the minute column — every minute by default.
    step: { type: Number, default: 1 },
});

const emit = defineEmits(['update:modelValue', 'change']);

const {
    anchor: root,
    panel,
    open,
    style,
    show,
    hide,
    contains,
} = useAnchoredPanel({ matchWidth: false });

const pad = (n) => String(n).padStart(2, '0');

/** "HH:MM" (or "HH:MM:SS") → { hour, minute }, or null for anything else. */
function parse(value) {
    const m = /^(\d{1,2}):(\d{2})/.exec(String(value || '').trim());
    if (!m) return null;
    const hour = Number(m[1]);
    const minute = Number(m[2]);
    if (hour > 23 || minute > 59) return null;
    return { hour, minute };
}

const selected = computed(() => parse(props.modelValue));
const hasValue = computed(() => selected.value !== null);

const display = computed(() => {
    const v = selected.value;
    if (!v) return '';
    const h12 = v.hour % 12 || 12;
    return `${h12}:${pad(v.minute)} ${v.hour < 12 ? 'am' : 'pm'}`;
});

// What the two columns are showing. A value typed elsewhere moves them.
const draft = ref({ hour: selected.value?.hour ?? 9, minute: selected.value?.minute ?? 0 });
watch(selected, (v) => {
    if (v) draft.value = { hour: v.hour, minute: v.minute };
});

const hours = Array.from({ length: 24 }, (_, h) => ({ value: h, label: `${h % 12 || 12} ${h < 12 ? 'am' : 'pm'}` }));
const minutes = computed(() => {
    const step = Math.max(1, Math.min(30, props.step));
    const out = [];
    for (let m = 0; m < 60; m += step) out.push({ value: m, label: pad(m) });
    // A value off the grid (a 7:43 clock-in) still has to show as chosen.
    const chosen = selected.value?.minute;
    if (chosen !== undefined && chosen % step !== 0) out.push({ value: chosen, label: pad(chosen) });
    return out.sort((a, b) => a.value - b.value);
});

function commit(hour, minute) {
    const value = `${pad(hour)}:${pad(minute)}`;
    emit('update:modelValue', value);
    emit('change', value);
}

function pickHour(h) {
    draft.value.hour = h;
    commit(h, draft.value.minute);
}

function pickMinute(m) {
    draft.value.minute = m;
    commit(draft.value.hour, m);
    hide();
}

function pickNow() {
    const now = new Date();
    commit(now.getHours(), now.getMinutes());
    hide();
}

function clear() {
    emit('update:modelValue', '');
    emit('change', '');
    hide();
}

const hourList = ref(null);
const minuteList = ref(null);

async function toggle() {
    if (props.disabled) return;
    if (open.value) {
        hide();
        return;
    }
    await show();
    await nextTick();
    // Land on the chosen entries rather than at 12 am every time.
    hourList.value?.querySelector('[data-chosen]')?.scrollIntoView({ block: 'center' });
    minuteList.value?.querySelector('[data-chosen]')?.scrollIntoView({ block: 'center' });
}

function onKey(e) {
    if (e.key === 'Escape' && open.value) hide();
}

function onClickOutside(e) {
    if (!open.value || contains(e.target)) return;
    if (e.target.closest?.('[data-anchored-panel]')) return;
    hide();
}

onMounted(() => document.addEventListener('mousedown', onClickOutside));
onUnmounted(() => document.removeEventListener('mousedown', onClickOutside));

const cell = 'block w-full rounded-md px-2 py-1 text-left text-xs tabular-nums transition-colors hover:bg-muted';
const chosenCell = 'bg-primary text-primary-foreground hover:bg-primary';
</script>

<template>
    <div ref="root" class="relative" @keydown="onKey">
        <button
            type="button"
            class="input flex items-center gap-2 text-left"
            :class="[open ? 'ring-1 ring-ring' : '', disabled ? 'cursor-not-allowed opacity-50' : '']"
            :disabled="disabled"
            @click="toggle"
        >
            <Clock class="size-4 shrink-0 opacity-60" />
            <span class="truncate" :class="hasValue ? 'text-foreground' : 'text-muted-foreground'">
                {{ display || placeholder }}
            </span>
            <span
                v-if="clearable && hasValue && !disabled"
                class="ml-auto shrink-0 rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground"
                role="button"
                tabindex="-1"
                title="Clear"
                @click.stop="clear"
            >
                <X class="size-3.5" />
            </span>
        </button>

        <teleport to="body">
            <div
                v-if="open"
                ref="panel"
                data-anchored-panel
                :style="style"
                class="w-48 rounded-md border bg-card p-1.5 shadow-lg"
                @keydown="onKey"
            >
                <div class="grid grid-cols-2 gap-1.5">
                    <div>
                        <p class="mb-1 px-2 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Hour</p>
                        <div ref="hourList" class="max-h-48 overflow-y-auto pr-0.5">
                            <button
                                v-for="h in hours"
                                :key="h.value"
                                type="button"
                                :class="[cell, draft.hour === h.value ? chosenCell : '']"
                                :data-chosen="draft.hour === h.value || null"
                                @click="pickHour(h.value)"
                            >{{ h.label }}</button>
                        </div>
                    </div>
                    <div>
                        <p class="mb-1 px-2 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Minute</p>
                        <div ref="minuteList" class="max-h-48 overflow-y-auto pr-0.5">
                            <button
                                v-for="m in minutes"
                                :key="m.value"
                                type="button"
                                :class="[cell, draft.minute === m.value ? chosenCell : '']"
                                :data-chosen="draft.minute === m.value || null"
                                @click="pickMinute(m.value)"
                            >:{{ m.label }}</button>
                        </div>
                    </div>
                </div>
                <div class="mt-2 flex items-center justify-between border-t pt-2">
                    <button type="button" class="btn-ghost !h-7 !px-2 !text-xs" @click="pickNow">Now</button>
                    <button v-if="clearable" type="button" class="btn-ghost !h-7 !px-2 !text-xs text-muted-foreground" @click="clear">Clear</button>
                </div>
            </div>
        </teleport>
    </div>
</template>
