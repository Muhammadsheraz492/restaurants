<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Http\Controllers\Controller;
use App\Services\Reports\ReportPdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Save PDF" for every report screen.
 *
 * The screen sends the report exactly as it shows it — KPI cards, filters and
 * the formatted cells of each visible table (resources/js/lib/reportExport.js)
 * — and this renders it in the shared report letterhead. The browser print
 * renders the same document, so the PDF and the printout always match.
 *
 * Nothing here reads report data: the PDF can only contain what the signed-in
 * user's own screen already showed them. Size limits keep one request from
 * tying up the renderer.
 */
class ReportDocumentPdfController extends Controller
{
    protected const MAX_ROWS = 5000;

    public function __construct(protected ReportPdfRenderer $pdfRenderer)
    {
    }

    public function __invoke(Request $request): Response
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:300'],
            'kicker' => ['nullable', 'string', 'max:80'],
            'filters' => ['present', 'array', 'max:12'],
            'filters.*.label' => ['required', 'string', 'max:60'],
            'filters.*.value' => ['nullable', 'string', 'max:200'],
            'sections' => ['required', 'array', 'min:1', 'max:20'],
            'sections.*.title' => ['required', 'string', 'max:120'],
            'sections.*.meta' => ['nullable', 'string', 'max:60'],
            'sections.*.summary' => ['sometimes', 'array', 'max:20'],
            'sections.*.summary.*.label' => ['nullable', 'string', 'max:80'],
            'sections.*.summary.*.value' => ['nullable', 'string', 'max:120'],
            'sections.*.summary.*.sub' => ['nullable', 'string', 'max:160'],
            'sections.*.columns' => ['required', 'array', 'min:1', 'max:20'],
            'sections.*.columns.*.label' => ['nullable', 'string', 'max:80'],
            'sections.*.columns.*.numeric' => ['boolean'],
            'sections.*.columns.*.width' => ['numeric', 'min:0', 'max:100'],
            'sections.*.rows' => ['present', 'array'],
            'sections.*.rows.*.type' => ['required', Rule::in(['row', 'group', 'total', 'grand', 'note'])],
            'sections.*.rows.*.cells' => ['required', 'array', 'min:1', 'max:20'],
            'sections.*.rows.*.cells.*.text' => ['nullable', 'string', 'max:500'],
            'sections.*.rows.*.cells.*.colspan' => ['integer', 'min:1', 'max:20'],
        ]);

        $rowCount = collect($data['sections'])->sum(fn (array $section): int => count($section['rows']));
        if ($rowCount > self::MAX_ROWS) {
            abort(422, 'This report is too large for one PDF. Narrow the filters and try again.');
        }

        // Large ledgers take a while to lay out.
        @set_time_limit(120);

        $sections = array_map(fn (array $section): array => $this->section($section), $data['sections']);
        $title = $data['title'];

        return $this->pdfRenderer->download('reports.pdf.document', [
            ...$this->pdfRenderer->letterhead($request),
            'documentTitle' => $title,
            'documentDescription' => (string) ($data['description'] ?? ''),
            'documentKicker' => $data['kicker'] ?: $title,
            'filters' => array_map(fn (array $filter): array => [
                'label' => $filter['label'],
                'value' => (string) ($filter['value'] ?? ''),
            ], $data['filters']),
            'sections' => $sections,
        ], Str::slug($title).'-'.now()->format('Y-m-d'));
    }

    /**
     * Normalise one section: fill defaults and mark which cells sit under a
     * numeric column, which the view needs for the number styling.
     *
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>
     */
    protected function section(array $section): array
    {
        $columns = array_map(fn (array $column): array => [
            'label' => (string) ($column['label'] ?? ''),
            'numeric' => (bool) ($column['numeric'] ?? false),
            'width' => (float) ($column['width'] ?? 0),
        ], array_values($section['columns']));

        // Columns without a width share whatever the others leave.
        $missing = collect($columns)->where('width', '<=', 0)->count();
        if ($missing) {
            $share = max(0, 100 - collect($columns)->sum('width')) / $missing;
            $columns = array_map(fn (array $column): array => $column['width'] > 0 ? $column : [...$column, 'width' => $share], $columns);
        }

        $rows = array_map(function (array $row) use ($columns): array {
            $position = 0;
            $cells = [];
            foreach (array_values($row['cells']) as $cell) {
                $colspan = (int) ($cell['colspan'] ?? 1);
                $cells[] = [
                    'text' => (string) ($cell['text'] ?? ''),
                    'colspan' => $colspan,
                    'numeric' => $colspan === 1 && ($columns[$position]['numeric'] ?? false),
                ];
                $position += $colspan;
            }

            return ['type' => $row['type'], 'cells' => $cells];
        }, array_values($section['rows']));

        $summary = array_map(fn (array $card): array => [
            'label' => (string) ($card['label'] ?? ''),
            'value' => (string) ($card['value'] ?? ''),
            'sub' => (string) ($card['sub'] ?? ''),
        ], array_filter(
            $section['summary'] ?? [],
            fn (array $card): bool => ($card['label'] ?? '') !== '' || ($card['value'] ?? '') !== '',
        ));

        return [
            'title' => $section['title'],
            'meta' => (string) ($section['meta'] ?? ''),
            // Sized here as well as in the browser, so the PDF never depends
            // on the client getting the font steps right.
            'summary' => ReportPdfRenderer::sizeKpis($summary),
            'columns' => $columns,
            'rows' => $rows,
        ];
    }
}
