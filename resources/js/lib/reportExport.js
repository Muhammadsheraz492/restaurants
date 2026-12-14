import { nextTick } from 'vue';
import { api } from '@/lib/http';

/**
 * Print / PDF export for report screens.
 *
 * A report is exported from what the screen already shows: the KPI cards, the
 * filter bar and every visible table inside the page's export root. DataTable
 * and FilterBar register themselves here so the export can ask a table for all
 * of its rows (not just the current page) and a filter bar for readable values.
 * Hand-written tables opt in with `data-export-table`, and mark special rows
 * with `data-export-row="group" | "total" | "grand"`.
 *
 * The result is one plain document object. The browser print
 * (components/print/ReportPrintDocument.vue) and the server PDF
 * (resources/views/reports/pdf/document.blade.php) both render that same
 * object, which is what keeps the two identical.
 */

const exporters = new WeakMap();

/** Called by DataTable / FilterBar with their root element. */
export function registerExporter(element, exporter) {
    if (element) exporters.set(element, exporter);
}

export function unregisterExporter(element) {
    if (element) exporters.delete(element);
}

const SHORT_MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** "2026-10-05" → "05 Oct 2026", the same as PHP's d M Y in the PDF. */
export function readableDate(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ''));
    if (!match) return value ? String(value) : '';

    return `${match[3]} ${SHORT_MONTHS[Number(match[2]) - 1]} ${match[1]}`;
}

const isVisible = (element) => !!element && element.getClientRects().length > 0;

// The PDF's built-in Helvetica has no glyph for these, so the PDF would print
// "?". Swap them for plain equivalents in both the print and the PDF.
const PLAIN_TEXT = { '−': '-', '→': '->', '←': '<-', '≤': '<=', '≥': '>=' };

/** Visible text of a cell, keeping the line breaks the screen shows. */
function cellText(element) {
    return (element.innerText ?? element.textContent ?? '')
        .replace(/[−→←≤≥]/g, (character) => PLAIN_TEXT[character])
        .split('\n')
        .map((line) => line.replace(/\s+/g, ' ').trim())
        .filter(Boolean)
        .join('\n');
}

const isActionsCell = (cell) => cell.classList.contains('col-actions');

/** The heading a section is introduced by on screen, if any. */
function headingFor(table, root) {
    if (table.dataset.exportTitle) return table.dataset.exportTitle;

    let node = table;
    while (node && node !== root) {
        let sibling = node.previousElementSibling;
        while (sibling) {
            const heading = /^H[1-4]$/.test(sibling.tagName) ? sibling : sibling.querySelector?.('h2, h3');
            if (heading && isVisible(heading)) return cellText(heading);
            sibling = sibling.previousElementSibling;
        }
        node = node.parentElement;
    }

    return '';
}

/** Read one rendered <table> into columns and typed rows. */
export function readTable(table) {
    const headRow = [...table.querySelectorAll('thead tr')].pop();
    const columns = headRow
        ? [...headRow.children].filter((cell) => !isActionsCell(cell)).map((cell) => ({
            label: cellText(cell),
            numeric: cell.classList.contains('text-right'),
        }))
        : [];
    const width = columns.length || 1;

    const rows = [];
    const bodyRows = [
        ...[...table.tBodies].flatMap((body) => [...body.rows].map((row) => [row, false])),
        ...(table.tFoot ? [...table.tFoot.rows].map((row) => [row, true]) : []),
    ];

    for (const [row, isFoot] of bodyRows) {
        const cells = [...row.cells].filter((cell) => !isActionsCell(cell));
        if (!cells.length) continue;

        // Spans never run past the printed columns (an empty-state cell also
        // spans the actions column, which is not printed).
        let remaining = width;
        const parsed = cells.map((cell) => {
            const colspan = Math.max(1, Math.min(cell.colSpan || 1, remaining));
            remaining = Math.max(1, remaining - colspan);
            return { text: cellText(cell), colspan };
        });

        let type = row.dataset.exportRow || (isFoot ? 'total' : 'row');
        // A lone full-width cell is a message such as "No data for this period."
        if (!row.dataset.exportRow && !isFoot && parsed.length === 1 && parsed[0].colspan >= width && width > 1) {
            type = 'note';
        }

        rows.push({ type, cells: parsed });
    }

    return { columns, rows, rowCount: rows.filter((row) => row.type === 'row').length };
}

/**
 * Font step for a KPI value so a long amount fits its box instead of wrapping.
 * The boxes share the row (up to five per row), so the room depends on how
 * many there are. Same thresholds as ReportPdfRenderer::sizeKpis().
 */
export function kpiSize(value, perRow) {
    const capacity = { 1: 80, 2: 40, 3: 26, 4: 19, 5: 15 }[Math.min(Math.max(perRow, 1), 5)];
    const length = String(value ?? '').length;
    if (length <= capacity) return '';

    return length <= capacity * 1.35 ? 'sm' : 'xs';
}

/** Lay KPI cards out as the print and PDF draw them: size steps included. */
export function sizeKpis(cards) {
    const perRow = Math.min(cards.length, 5);

    return cards.map((card) => ({
        ...card,
        // "Rs 1,234" must never break between the currency and the amount.
        value: String(card.value ?? '').replace(/^Rs /, 'Rs '),
        size: kpiSize(card.value, perRow),
    }));
}

/** KPI cards in the export root, in screen order. */
function readKpis(root) {
    return [...root.querySelectorAll('.kpi-card-value')]
        .filter(isVisible)
        .map((value) => {
            const card = value.parentElement;
            return {
                label: cellText(card.querySelector('.kpi-card-label') || card),
                value: cellText(value),
                sub: card.querySelector('.kpi-card-support-text') ? cellText(card.querySelector('.kpi-card-support-text')) : '',
            };
        })
        .filter((card) => card.label || card.value);
}

/*
 * Amount columns never wrap, so they must be wide enough for their longest
 * value. Widths in points on the A4 content area (190mm), at the 8px table
 * size: body text is Helvetica/Arial, headers and total rows are the wider
 * heavy face.
 */
const CONTENT_PT = 538.6;
const BODY_CHAR_PT = 3.1;
const HEAVY_CHAR_PT = 3.7;
const CELL_PADDING_PT = 8;

/**
 * Turn weights into percentages, then widen any amount column that would be
 * too narrow for its longest value (`needs`, in points), taking the room from
 * the text columns, which can wrap.
 */
export function fitColumnWidths(weights, numeric, needs) {
    const total = weights.reduce((sum, weight) => sum + weight, 0) || 1;
    const widths = weights.map((weight) => (weight / total) * 100);
    const minimum = needs.map((need, index) => (numeric[index] ? Math.min((need / CONTENT_PT) * 100, 40) : 0));

    const shortfall = widths.reduce((sum, width, index) => sum + Math.max(0, minimum[index] - width), 0);
    if (shortfall > 0) {
        const textIndexes = widths.map((_, index) => index).filter((index) => !numeric[index]);
        const textTotal = textIndexes.reduce((sum, index) => sum + widths[index], 0);
        widths.forEach((width, index) => {
            if (numeric[index]) widths[index] = Math.max(width, minimum[index]);
        });
        if (textTotal > 0) {
            textIndexes.forEach((index) => {
                widths[index] = Math.max(widths[index] - shortfall * (widths[index] / textTotal), 4);
            });
        }
        const sum = widths.reduce((total_, width) => total_ + width, 0) || 1;
        widths.forEach((width, index) => { widths[index] = (width / sum) * 100; });
    }

    return widths.map((width) => Math.round(width * 1000) / 1000);
}

/** Points a single line of text needs in a cell. */
export const textNeed = (text, heavy = false) => String(text ?? '').length * (heavy ? HEAVY_CHAR_PT : BODY_CHAR_PT) + CELL_PADDING_PT;

/** Column widths (percent) for a section, from its labels and cell text. */
export function columnWidths(columns, rows) {
    const weights = [];
    const needs = [];

    columns.forEach((column, index) => {
        const lengths = [column.label.length];
        let need = textNeed(column.label, true);

        // Totals usually come last, so every total row is measured even when
        // the body sample stops at 200 rows.
        let bodyRows = 0;
        for (const row of rows) {
            if (row.type === 'group' || row.type === 'note') continue;
            const heavy = row.type === 'total' || row.type === 'grand';
            if (!heavy && ++bodyRows > 200) continue;

            let position = 0;
            for (const cell of row.cells) {
                if (position === index && cell.colspan === 1) {
                    for (const line of cell.text.split('\n')) {
                        lengths.push(line.length);
                        need = Math.max(need, textNeed(line, heavy));
                    }
                }
                position += cell.colspan;
            }
        }
        const longest = Math.max(...lengths);

        weights.push(Math.min(Math.max(longest * (column.numeric ? 0.8 : 0.95), column.numeric ? 8 : 12), column.numeric ? 20 : 30));
        needs.push(need);
    });

    return fitColumnWidths(weights, columns.map((column) => !!column.numeric), needs);
}

/**
 * Build the export document from the page.
 *
 * @param {HTMLElement} root   the report page's export root
 * @param {object} options     { title, description, kicker, sectionTitle, filters }
 */
export async function collectReport(root, options = {}) {
    // Tables show every row while they are read, then go back to their page.
    const restores = [];
    for (const element of root.querySelectorAll('[data-export-table]')) {
        const exporter = exporters.get(element);
        if (exporter?.expand && isVisible(element)) restores.push(await exporter.expand());
    }
    await nextTick();

    try {
        const filterBar = [...root.querySelectorAll('[data-export-filters]')].find(isVisible);
        const filters = options.filters || exporters.get(filterBar)?.filters?.() || [];

        const sections = [...root.querySelectorAll('[data-export-table]')]
            .filter(isVisible)
            .map((element) => {
                const table = element.tagName === 'TABLE' ? element : element.querySelector('table');
                if (!table) return null;

                const read = readTable(table);
                const widths = columnWidths(read.columns, read.rows);
                const columns = read.columns.map((column, index) => ({ ...column, width: widths[index] }));

                return {
                    title: headingFor(element, root) || options.sectionTitle || options.title || 'Report',
                    meta: `${read.rowCount.toLocaleString('en-PK')} rows`,
                    columns,
                    rows: read.rows,
                };
            })
            .filter((section) => section && section.columns.length);

        if (sections.length) sections[0].summary = sizeKpis(readKpis(root));

        return {
            title: options.title || 'Report',
            description: options.description || '',
            kicker: options.kicker || options.title || 'Report',
            filters,
            sections,
        };
    } finally {
        restores.forEach((restore) => restore?.());
    }
}

/** Ask the server to render the document as a PDF and save it. */
export async function downloadReportPdf(document_, filename) {
    const response = await api.post('/v1/reports/document-pdf', document_, {
        responseType: 'blob',
        toast: false,
    });
    const blob = response.data instanceof Blob ? response.data : new Blob([response.data], { type: 'application/pdf' });
    const url = URL.createObjectURL(blob);
    const link = window.document.createElement('a');
    link.href = url;
    link.download = filename.endsWith('.pdf') ? filename : `${filename}.pdf`;
    window.document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/** A safe file name from a title and the period. */
export function reportFilename(title, from, to) {
    const slug = String(title || 'report').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

    return `${slug}-${from || 'all-dates'}-to-${to || 'all-dates'}`;
}
