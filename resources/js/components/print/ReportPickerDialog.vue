<script setup>
import { computed } from 'vue';
import { CheckSquare, FileDown, Printer, Square } from 'lucide-vue-next';

/**
 * "Choose reports to print / download", shared by the sales report and every
 * other report screen (ReportExportActions). The header with its actions and
 * the select-all bar stay put; only the list of report types scrolls.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    kicker: { type: String, default: 'Reports' },
    // 'print' | 'pdf'
    mode: { type: String, default: 'print' },
    // [{ key, label, description? }]
    reports: { type: Array, default: () => [] },
    // The report on screen; it stays selected when the selection is cleared.
    current: { type: String, default: '' },
    modelValue: { type: Array, default: () => [] },
    busy: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'close', 'confirm']);

const allSelected = computed(() => props.reports.length > 0 && props.reports.every((item) => props.modelValue.includes(item.key)));

function toggle(key) {
    if (props.modelValue.includes(key)) {
        // At least one report is always selected.
        if (props.modelValue.length === 1) return;
        emit('update:modelValue', props.modelValue.filter((item) => item !== key));
        return;
    }

    emit('update:modelValue', [...props.modelValue, key]);
}

function toggleAll() {
    emit('update:modelValue', allSelected.value
        ? [props.current || props.reports[0]?.key].filter(Boolean)
        : props.reports.map((item) => item.key));
}
</script>

<template>
    <Teleport to="body">
        <div v-if="open" class="report-picker-backdrop" role="presentation" @click.self="emit('close')">
            <section class="report-picker" role="dialog" aria-modal="true" aria-labelledby="report-picker-title">
                <header class="report-picker-header">
                    <div class="min-w-0">
                        <p class="report-picker-kicker">{{ kicker }}</p>
                        <h2 id="report-picker-title">Choose reports to {{ mode === 'pdf' ? 'download' : 'print' }}</h2>
                        <p class="report-picker-hint">Select one or more report types. The current filters will be used for all selected reports.</p>
                    </div>
                    <div class="report-picker-actions">
                        <button class="btn-outline" type="button" @click="emit('close')">Cancel</button>
                        <button class="btn-primary" type="button" :disabled="!modelValue.length || busy" @click="emit('confirm')">
                            <FileDown v-if="mode === 'pdf'" class="size-4" />
                            <Printer v-else class="size-4" />
                            {{ mode === 'pdf' ? 'Download PDF' : 'Print selected' }}
                        </button>
                    </div>
                </header>

                <div class="report-picker-toolbar">
                    <button class="report-picker-select-all" type="button" @click="toggleAll">
                        <CheckSquare v-if="allSelected" class="size-4" />
                        <Square v-else class="size-4" />
                        {{ allSelected ? 'Clear selection' : 'Select all' }}
                    </button>
                    <span>{{ modelValue.length }} of {{ reports.length }} selected</span>
                </div>

                <div class="report-picker-options">
                    <label v-for="item in reports" :key="item.key" class="report-picker-option">
                        <input type="checkbox" :checked="modelValue.includes(item.key)" @change="toggle(item.key)" />
                        <span class="report-picker-option-copy">
                            <strong>{{ item.label }}</strong>
                            <small v-if="item.description">{{ item.description }}</small>
                        </span>
                        <span v-if="current === item.key" class="report-picker-current">Current</span>
                    </label>
                </div>
            </section>
        </div>
    </Teleport>
</template>

<style scoped>
.report-picker-backdrop {
    position: fixed;
    inset: 0;
    z-index: 100;
    display: grid;
    place-items: center;
    padding: 1rem;
    background: hsl(222 47% 11% / .45);
}

/* A column: header and toolbar keep their height, the list takes the rest. */
.report-picker {
    display: flex;
    flex-direction: column;
    width: min(100%, 40rem);
    max-height: min(90vh, 42rem);
    overflow: hidden;
    border: 1px solid hsl(var(--border));
    border-radius: 1rem;
    background: hsl(var(--card));
    color: hsl(var(--card-foreground));
    box-shadow: 0 24px 70px hsl(222 47% 11% / .2);
}

.report-picker-header {
    display: flex;
    flex: none;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: .75rem 1rem;
    padding: 1rem 1.1rem;
    border-bottom: 1px solid hsl(var(--border));
}

.report-picker-header h2 {
    margin: .2rem 0 0;
    font-size: 1.05rem;
    font-weight: 700;
}

.report-picker-kicker {
    color: hsl(var(--primary));
    font-size: .68rem;
    font-weight: 700;
    letter-spacing: .12em;
    text-transform: uppercase;
}

.report-picker-hint {
    margin: .35rem 0 0;
    color: hsl(var(--muted-foreground));
    font-size: .78rem;
}

.report-picker-actions {
    display: flex;
    flex-wrap: wrap;
    gap: .5rem;
}

.report-picker-toolbar {
    display: flex;
    flex: none;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    padding: .55rem 1.1rem;
    border-bottom: 1px solid hsl(var(--border));
    background: hsl(var(--muted) / .35);
    color: hsl(var(--muted-foreground));
    font-size: .75rem;
}

.report-picker-select-all {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    border-radius: .4rem;
    color: hsl(var(--primary));
    font-size: .8rem;
    font-weight: 600;
}

.report-picker-select-all:hover {
    text-decoration: underline;
}

/* The only part that scrolls. */
.report-picker-options {
    display: grid;
    flex: 1 1 auto;
    gap: .45rem;
    min-height: 0;
    overflow-y: auto;
    padding: .8rem 1.1rem 1rem;
}

.report-picker-option {
    display: flex;
    align-items: center;
    gap: .7rem;
    min-height: 3.1rem;
    padding: .65rem .7rem;
    border: 1px solid hsl(var(--border));
    border-radius: .65rem;
    cursor: pointer;
}

.report-picker-option:hover {
    border-color: hsl(var(--primary) / .45);
    background: hsl(var(--primary) / .04);
}

.report-picker-option input {
    width: 1rem;
    height: 1rem;
    accent-color: hsl(var(--primary));
}

.report-picker-option-copy {
    display: grid;
    min-width: 0;
    flex: 1;
}

.report-picker-option-copy strong {
    font-size: .86rem;
}

.report-picker-option-copy small {
    margin-top: .1rem;
    color: hsl(var(--muted-foreground));
    font-size: .72rem;
}

.report-picker-current {
    border-radius: 999px;
    background: hsl(var(--primary) / .1);
    padding: .2rem .5rem;
    color: hsl(var(--primary));
    font-size: .68rem;
    font-weight: 700;
}
</style>
