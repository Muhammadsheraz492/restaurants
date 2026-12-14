<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { Calendar, ChevronLeft, ChevronRight, X } from 'lucide-vue-next';
import SearchableSelect from '@/components/SearchableSelect.vue';
import { useAnchoredPanel } from '@/composables/useAnchoredPanel';

/**
 * A date field that opens a calendar (mirrors the inventory-pos date picker),
 * with one thing the reference does not have: **month and year dropdowns**.
 *
 * Paging a month at a time is fine for "last Tuesday" and hopeless for "March
 * two years ago" — a date filter is asked that question constantly, so the
 * month and the year are picked directly rather than clicked towards.
 *
 * The value on the wire is a plain `YYYY-MM-DD` string, the same shape a
 * native date input emits and every filter in this app already sends. Dates
 * are handled as their three numbers throughout, never as a Date built from a
 * string — that would drag the value across a timezone and land the day before.
 */
const props = defineProps({
    modelValue: { type: [String, null], default: '' },
    placeholder: { type: String, default: 'Pick a date' },
    disabled: { type: Boolean, default: false },
    clearable: { type: Boolean, default: true },
    // Both inclusive, as YYYY-MM-DD.
    min: { type: String, default: '' },
    max: { type: String, default: '' },
    // How far the year dropdown reaches around today. Half a century back
    // covers a birth date or an opening balance without anyone paging for it.
    yearsBack: { type: Number, default: 50 },
    yearsForward: { type: Number, default: 5 },
});

const emit = defineEmits(['update:modelValue', 'change']);

const MONTHS = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
];
// Monday-first: that is how a week reads here, and how the rota is written.
const WEEKDAYS = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];

const pad = (n) => String(n).padStart(2, '0');
const iso = (y, m, d) => `${y}-${pad(m + 1)}-${pad(d)}`;

/** `YYYY-MM-DD` to its three numbers, or null if it is not one. */
function parse(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value ?? ''));
    if (!match) return null;

    const [, y, m, d] = match.map(Number);
    // Reject the impossible (31 February) rather than silently rolling it over.
    const probe = new Date(y, m - 1, d);
    if (probe.getFullYear() !== y || probe.getMonth() !== m - 1 || probe.getDate() !== d) return null;

    return { year: y, month: m - 1, day: d };
}

// The calendar is drawn on <body> and pinned to the field, so a date column in
// a table is neither clipped by the scroll box nor painted under a sticky
// header. matchWidth is off: the grid needs its own width, not the cell's.
const {
    anchor: root,
    panel,
    open,
    style,
    show,
    hide,
    contains,
} = useAnchoredPanel({ matchWidth: false });

const selected = computed(() => parse(props.modelValue));
const hasValue = computed(() => selected.value !== null);

const now = new Date();
// Which month the grid is showing — the selected date's, or this one.
const view = ref({
    year: selected.value?.year ?? now.getFullYear(),
    month: selected.value?.month ?? now.getMonth(),
});

// Typing a date elsewhere (a preset button, a reset) moves the grid to it.
watch(selected, (value) => {
    if (value) view.value = { year: value.year, month: value.month };
});

const display = computed(() => {
    const value = selected.value;
    if (!value) return '';

    return new Date(value.year, value.month, value.day)
        .toLocaleDateString('en-PK', { day: 'numeric', month: 'short', year: 'numeric' });
});

const monthOptions = MONTHS.map((label, value) => ({ value, label }));

const yearOptions = computed(() => {
    const current = now.getFullYear();
    let first = current - props.yearsBack;
    let last = current + props.yearsForward;

    // A value outside the default window must still be reachable — and stay
    // visible in the dropdown once it is picked.
    if (selected.value) {
        first = Math.min(first, selected.value.year);
        last = Math.max(last, selected.value.year);
    }
    first = Math.min(first, view.value.year);
    last = Math.max(last, view.value.year);

    const years = [];
    for (let y = last; y >= first; y -= 1) years.push({ value: y, label: String(y) });

    return years;
});

/**
 * Six weeks of cells, always — a grid that changes height as you page through
 * the months makes the buttons move under the cursor.
 */
const weeks = computed(() => {
    const { year, month } = view.value;
    // Compare against the PARSED value, so a stray space or a different
    // spelling of the same day still highlights the right cell.
    const chosen = selected.value
        ? iso(selected.value.year, selected.value.month, selected.value.day)
        : null;
    const firstOfMonth = new Date(year, month, 1);
    // getDay() is Sunday-first; shift it so Monday is column 0.
    const lead = (firstOfMonth.getDay() + 6) % 7;
    const start = new Date(year, month, 1 - lead);

    const cells = [];
    for (let i = 0; i < 42; i += 1) {
        const date = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
        const value = iso(date.getFullYear(), date.getMonth(), date.getDate());

        cells.push({
            value,
            day: date.getDate(),
            inMonth: date.getMonth() === month && date.getFullYear() === year,
            isToday: value === iso(now.getFullYear(), now.getMonth(), now.getDate()),
            isSelected: value === chosen,
            // Boolean(), not the bare expression: with no min/max the `&&`
            // yields the empty STRING, and Vue treats `:disabled=""` on a
            // native button as disabled — which quietly made every day in
            // every picker unclickable.
            disabled: Boolean((props.min && value < props.min) || (props.max && value > props.max)),
        });
    }

    return [0, 1, 2, 3, 4, 5].map((w) => cells.slice(w * 7, w * 7 + 7));
});

function shiftMonth(step) {
    const next = new Date(view.value.year, view.value.month + step, 1);
    view.value = { year: next.getFullYear(), month: next.getMonth() };
}

function setMonth(month) {
    view.value = { ...view.value, month: Number(month) };
}

function setYear(year) {
    view.value = { ...view.value, year: Number(year) };
}

function pick(cell) {
    if (cell.disabled) return;

    emit('update:modelValue', cell.value);
    emit('change', cell.value);
    hide();
}

const todayValue = computed(() => iso(now.getFullYear(), now.getMonth(), now.getDate()));

// Today is still a date like any other: a range that excludes it must exclude
// it here too, or the button would set a value the field itself refuses.
const todayAllowed = computed(() =>
    !((props.min && todayValue.value < props.min) || (props.max && todayValue.value > props.max)),
);

function pickToday() {
    pick({ value: todayValue.value, disabled: !todayAllowed.value });
}

function clear() {
    emit('update:modelValue', '');
    emit('change', '');
    hide();
}

/* ---- Opening and closing ------------------------------------------------ */

async function toggle() {
    if (props.disabled) return;

    if (open.value) {
        hide();
        return;
    }

    // Reopening always lands on the selected date's month, never wherever the
    // last visit happened to leave the grid.
    if (selected.value) {
        view.value = { year: selected.value.year, month: selected.value.month };
    }

    await show();
}

function onKey(e) {
    if (e.key === 'Escape' && open.value) {
        e.preventDefault();
        hide();
    }
}

function onClickOutside(e) {
    if (!open.value || contains(e.target)) return;

    // The month and year selects sit inside this calendar but are teleported
    // out of it, so their lists are not inside the panel either. Any click
    // that lands in another floating panel is left to that panel to deal with
    // — closing here would take the calendar down before a month could be
    // picked, which is what sank the previous attempt at this.
    if (e.target.closest?.('[data-anchored-panel]')) return;

    hide();
}

onMounted(() => document.addEventListener('mousedown', onClickOutside));
onUnmounted(() => document.removeEventListener('mousedown', onClickOutside));
</script>

<template>
    <div ref="root" class="relative" @keydown="onKey">
        <button
            type="button"
            class="input flex items-center gap-2 text-left"
            :class="[
                open ? 'ring-1 ring-ring' : '',
                disabled ? 'cursor-not-allowed opacity-50' : '',
            ]"
            :disabled="disabled"
            @click="toggle"
        >
            <Calendar class="size-4 shrink-0 opacity-60" />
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
            class="w-[18rem] overflow-auto rounded-md border bg-card p-2.5 shadow-lg"
            @keydown="onKey"
        >
            <!-- Month and year are PICKED, not paged towards. -->
            <div class="flex items-center gap-1.5">
                <button
                    type="button"
                    class="btn-ghost !h-8 !w-8 shrink-0 !px-0"
                    title="Previous month"
                    @click="shiftMonth(-1)"
                >
                    <ChevronLeft class="size-4" />
                </button>

                <div class="min-w-0 flex-1">
                    <SearchableSelect
                        :model-value="view.month"
                        :options="monthOptions"
                        :clearable="false"
                        :search-after="99"
                        @update:model-value="setMonth"
                    />
                </div>
                <div class="w-24 shrink-0">
                    <SearchableSelect
                        :model-value="view.year"
                        :options="yearOptions"
                        :clearable="false"
                        @update:model-value="setYear"
                    />
                </div>

                <button
                    type="button"
                    class="btn-ghost !h-8 !w-8 shrink-0 !px-0"
                    title="Next month"
                    @click="shiftMonth(1)"
                >
                    <ChevronRight class="size-4" />
                </button>
            </div>

            <div class="mt-2 grid grid-cols-7 gap-0.5 text-center text-[11px] font-medium text-muted-foreground">
                <span v-for="d in WEEKDAYS" :key="d" class="py-1">{{ d }}</span>
            </div>

            <div class="mt-0.5 space-y-0.5">
                <div v-for="(week, wi) in weeks" :key="wi" class="grid grid-cols-7 gap-0.5">
                    <button
                        v-for="cell in week"
                        :key="cell.value"
                        type="button"
                        class="h-7 rounded-md text-xs transition-colors"
                        :class="[
                            cell.isSelected
                                ? 'bg-primary font-semibold text-primary-foreground'
                                : cell.inMonth
                                    ? 'text-foreground hover:bg-accent hover:text-accent-foreground'
                                    : 'text-muted-foreground/50 hover:bg-accent/50',
                            cell.isToday && !cell.isSelected ? 'ring-1 ring-inset ring-primary/40' : '',
                            cell.disabled ? 'pointer-events-none opacity-30' : '',
                        ]"
                        :disabled="cell.disabled"
                        @click="pick(cell)"
                    >
                        {{ cell.day }}
                    </button>
                </div>
            </div>

            <div class="mt-2 flex items-center justify-between border-t pt-2">
                <button
                    type="button"
                    class="btn-ghost !h-8 text-sm"
                    :disabled="!todayAllowed"
                    @click="pickToday"
                >
                    Today
                </button>
                <button
                    v-if="clearable && hasValue"
                    type="button"
                    class="btn-ghost !h-8 text-sm text-muted-foreground"
                    @click="clear"
                >
                    Clear
                </button>
            </div>
        </div>
        </teleport>
    </div>
</template>
