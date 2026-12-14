<script setup>
import { computed, nextTick, ref, unref } from 'vue';
import { FileDown, Loader2, Printer } from 'lucide-vue-next';
import ReportPickerDialog from '@/components/print/ReportPickerDialog.vue';
import ReportPrintDocument from '@/components/print/ReportPrintDocument.vue';
import { collectReport, downloadReportPdf } from '@/lib/reportExport';
import { autoHideRef } from '@/lib/autoHide';

/**
 * "Print report" and "Save PDF" for a report screen. Both export what the
 * screen shows inside `target` (KPI cards, filters, visible tables), so the
 * printout, the PDF and the screen always agree.
 *
 * A screen with several report types (tabs) passes `reports`, the active one
 * and a `selectReport(key)` that switches tab and resolves once its data has
 * loaded. The buttons then open a picker, like the sales report's, and every
 * chosen report is collected in turn before the screen returns to its tab.
 *
 *   <ReportExportActions :target="reportRoot" title="Menu reports"
 *       :reports="tabs" :active-report="activeTab" :select-report="chooseTab" />
 */
const props = defineProps({
    // The export root: an element, or a ref to one.
    target: { type: [Object, Function], default: null },
    title: { type: String, required: true },
    description: { type: String, default: '' },
    kicker: { type: String, default: '' },
    // Title for a table that has no heading of its own (usually the active tab).
    sectionTitle: { type: String, default: '' },
    // File name without the extension.
    filename: { type: String, default: 'report' },
    // Filters to print instead of reading the page's filter bar.
    filters: { type: Array, default: null },
    // Report types the picker offers: [{ key, label }].
    reports: { type: Array, default: () => [] },
    activeReport: { type: String, default: '' },
    selectReport: { type: Function, default: null },
    // For a screen that already holds every report's data (Sales): build the
    // export document from it, (keys) => document, instead of reading the
    // screen. The picker then needs no tab switching.
    buildDocument: { type: Function, default: null },
    // Hooks for pages whose table shows one server page at a time: load
    // every row first, and go back to the screen's page afterwards.
    beforeExport: { type: Function, default: null },
    afterExport: { type: Function, default: null },
    disabled: { type: Boolean, default: false },
});

const busy = ref('');
const error = autoHideRef('');
const printDocument = ref(null);
const preparing = ref(false);

const pickerOpen = ref(false);
const pickerMode = ref('print');
const selected = ref([]);
const canPick = computed(() => props.reports.length > 1 && (!!props.selectReport || !!props.buildDocument));

function root() {
    const target = typeof props.target === 'function' ? props.target() : unref(props.target);
    return target?.$el ?? target;
}

const labelFor = (key) => props.reports.find((report) => report.key === key)?.label || '';

async function collect(sectionTitle) {
    const element = root();
    if (!element) throw new Error('Nothing to export yet.');
    await nextTick();

    return collectReport(element, {
        title: props.title,
        description: props.description,
        kicker: props.kicker || props.title,
        sectionTitle,
        filters: props.filters,
    });
}

/** "Reports: 3 selected" when more than one report goes out together. */
function withSelection(document_, keys) {
    if (!keys || keys.length < 2) return document_;

    return { ...document_, filters: [...document_.filters, { label: 'Reports', value: `${keys.length} selected` }] };
}

/** Build the document for the current screen, or for each chosen report. */
async function build(keys = null) {
    if (props.buildDocument) {
        return withSelection(await props.buildDocument(keys || [props.activeReport].filter(Boolean)), keys);
    }

    if (props.beforeExport) await props.beforeExport();
    const original = props.activeReport;
    const parts = [];

    try {
        if (!keys) {
            parts.push(await collect(props.sectionTitle));
        } else {
            preparing.value = keys.some((key) => key !== original);
            for (const key of keys) {
                if (key !== props.activeReport) {
                    await props.selectReport(key);
                    await nextTick();
                }
                parts.push(await collect(labelFor(key)));
            }
        }
    } finally {
        if (keys && props.activeReport !== original) await props.selectReport(original);
        preparing.value = false;
        if (props.afterExport) await props.afterExport();
    }

    const sections = parts.flatMap((part) => part.sections);
    if (!sections.length) throw new Error('There is no table to export for this selection.');

    return withSelection({ ...parts[0], sections }, keys);
}

async function print(keys = null) {
    if (busy.value) return;
    busy.value = 'print';
    error.value = '';

    try {
        printDocument.value = await build(keys);
        await nextTick();
        // The print document is hidden on screen, so the browser would not
        // fetch the heavy report font until printing starts.
        try {
            await window.document.fonts?.load("16px 'Report Heavy'");
        } catch (_) {
            // Printing with the fallback font beats not printing at all.
        }

        const html = window.document.documentElement;
        const previousTitle = window.document.title;
        const finish = () => {
            html.classList.remove('report-printing');
            window.document.title = previousTitle;
        };
        html.classList.add('report-printing');
        window.document.title = props.filename;
        window.addEventListener('afterprint', finish, { once: true });
        window.print();
        window.setTimeout(finish, 1000);
    } catch (exception) {
        error.value = exception?.message || 'Could not print the report.';
    } finally {
        busy.value = '';
    }
}

async function savePdf(keys = null) {
    if (busy.value) return;
    busy.value = 'pdf';
    error.value = '';

    try {
        await downloadReportPdf(await build(keys), props.filename);
    } catch (exception) {
        error.value = exception?.response?.status === 422
            ? 'This report is too large for one PDF. Narrow the filters and try again.'
            : exception?.message || 'Could not download the PDF.';
    } finally {
        busy.value = '';
    }
}

function start(mode) {
    if (busy.value) return;
    if (!canPick.value) {
        mode === 'pdf' ? savePdf() : print();
        return;
    }

    pickerMode.value = mode;
    selected.value = [props.activeReport || props.reports[0].key];
    pickerOpen.value = true;
}

async function confirmPicker() {
    // Screen order, whatever order they were ticked in.
    const keys = props.reports.map((report) => report.key).filter((key) => selected.value.includes(key));
    pickerOpen.value = false;
    await nextTick();

    if (pickerMode.value === 'pdf') await savePdf(keys);
    else await print(keys);
}
</script>

<template>
    <div class="flex flex-col items-end gap-1">
        <div class="flex flex-wrap gap-2">
            <button class="btn-outline" type="button" :disabled="disabled || !!busy" @click="start('print')">
                <Loader2 v-if="busy === 'print'" class="size-4 animate-spin" />
                <Printer v-else class="size-4" />
                Print report
            </button>
            <button class="btn-primary" type="button" :disabled="disabled || !!busy" @click="start('pdf')">
                <Loader2 v-if="busy === 'pdf'" class="size-4 animate-spin" />
                <FileDown v-else class="size-4" />
                Save PDF
            </button>
        </div>
        <p v-if="error" class="text-xs text-destructive">{{ error }}</p>

        <ReportPickerDialog
            v-model="selected"
            :open="pickerOpen"
            :kicker="title"
            :mode="pickerMode"
            :reports="reports"
            :current="activeReport"
            :busy="!!busy"
            @close="pickerOpen = false"
            @confirm="confirmPicker"
        />

        <Teleport to="body">
            <!-- Covers the tab switching while the chosen reports are collected. -->
            <div v-if="preparing" class="report-export-backdrop" role="status" aria-live="polite">
                <div class="report-export-preparing">
                    <Loader2 class="size-5 animate-spin text-primary" />
                    Preparing report…
                </div>
            </div>
        </Teleport>

        <ReportPrintDocument :document="printDocument" />
    </div>
</template>

<style scoped>
.report-export-backdrop {
    position: fixed;
    inset: 0;
    z-index: 100;
    display: grid;
    place-items: center;
    padding: 1rem;
    background: hsl(222 47% 11% / .45);
}

.report-export-preparing {
    display: flex;
    align-items: center;
    gap: .6rem;
    border: 1px solid hsl(var(--border));
    border-radius: .8rem;
    background: hsl(var(--card));
    padding: .9rem 1.2rem;
    color: hsl(var(--card-foreground));
    font-size: .9rem;
    font-weight: 600;
    box-shadow: 0 24px 70px hsl(222 47% 11% / .2);
}
</style>
