<script setup>
import ReportPrintHeader from '@/components/print/ReportPrintHeader.vue';
import { useReportBranding } from '@/composables/useReportBranding';

/**
 * Browser-print rendering of an export document (see lib/reportExport.js).
 * Mirrors resources/views/reports/pdf/document.blade.php; keep the two in step.
 */
defineProps({
    document: { type: Object, default: null },
});

const { businessName, logoUrl, branchLabel, printTheme } = useReportBranding();

const rowClass = {
    group: 'report-print-group-row',
    total: 'report-print-total-row',
    grand: 'report-print-grand-row',
    note: 'report-print-note-row',
};

/** Up to five KPI boxes share a row. */
const summaryColumns = (cards) => ({ gridTemplateColumns: `repeat(${Math.min(cards.length, 5)}, minmax(0, 1fr))` });

/** Whether the cell starting at `cells[index]` sits under a numeric column. */
function numericAt(section, cells, index) {
    const position = cells.slice(0, index).reduce((sum, cell) => sum + cell.colspan, 0);
    return cells[index].colspan === 1 && !!section.columns[position]?.numeric;
}
</script>

<template>
    <Teleport to="body">
        <section v-if="document" class="report-print-root" :style="printTheme" aria-hidden="true">
            <ReportPrintHeader
                :business-name="businessName"
                :logo-url="logoUrl"
                :branch-label="branchLabel"
                :report-title="document.title"
                :description="document.description"
                :kicker="document.kicker"
                :filters="document.filters"
            />

            <div v-for="(section, sectionIndex) in document.sections" :key="sectionIndex" class="report-print-document">
                <div class="report-print-section-title">
                    <h3>{{ section.title }}</h3>
                    <span>{{ section.meta }}</span>
                </div>

                <div class="report-print-body">
                    <div v-if="section.summary?.length" class="report-print-summary" :style="summaryColumns(section.summary)">
                        <div v-for="(card, index) in section.summary" :key="index" class="report-print-summary-item">
                            <span>{{ card.label }}</span>
                            <strong :class="card.size ? `is-${card.size}` : ''">{{ card.value }}</strong>
                            <small v-if="card.sub">{{ card.sub }}</small>
                        </div>
                    </div>

                    <table class="report-print-table">
                        <colgroup>
                            <col v-for="(column, index) in section.columns" :key="index" :style="{ width: `${column.width}%` }" />
                        </colgroup>
                        <thead>
                            <tr>
                                <th
                                    v-for="(column, index) in section.columns"
                                    :key="index"
                                    :class="{ 'report-print-number': column.numeric, 'report-print-primary-column': index === 0 }"
                                >{{ column.label }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(row, rowIndex) in section.rows" :key="rowIndex" :class="rowClass[row.type]">
                                <td
                                    v-for="(cell, cellIndex) in row.cells"
                                    :key="cellIndex"
                                    :colspan="cell.colspan > 1 ? cell.colspan : undefined"
                                    :class="{
                                        'report-print-number': numericAt(section, row.cells, cellIndex),
                                        'report-print-primary-column': row.type === 'row' && cellIndex === 0,
                                    }"
                                >{{ cell.text }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    </Teleport>
</template>

<style src="./report-print.css"></style>
