<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $businessName }} - Sales reports</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 11mm 10mm 12mm;
        }

        * { box-sizing: border-box; font-family: Helvetica, Arial, sans-serif; }

        /* dompdf applies @page margins to <html>; zeroing html margin would
           cancel them and push content to the paper edge. */
        body {
            margin: 0;
            padding: 0;
            color: #43505f;
            background: #ffffff;
            font-family: Helvetica, Arial, sans-serif;
            font-size: 9px;
            line-height: 1.25;
        }

        .pdf-page-header {
            color: #43505f;
            font-family: Helvetica, Arial, sans-serif;
        }

        .pdf-brand {
            padding: 0 0 3mm;
            border-bottom: 1px dashed #333333;
            text-align: center;
            page-break-inside: avoid;
        }

        .pdf-logo {
            display: block;
            width: 18mm;
            height: 18mm;
            margin: 0 auto 1mm;
            object-fit: contain;
        }

        .pdf-brand h1 {
            margin: 0;
            color: {{ $primaryColor }};
            font-size: 19px;
            font-weight: bold;
            letter-spacing: .8px;
            line-height: 1.05;
            text-transform: uppercase;
        }

        .pdf-brand p {
            margin: 1mm 0 0;
            color: #64748b;
            font-size: 9px;
            font-weight: bold;
        }

        .pdf-title-row {
            display: table;
            width: 100%;
            padding: 3mm 0 2mm;
            border-bottom: 1px dashed #333333;
            page-break-inside: avoid;
        }

        .pdf-title-copy,
        .pdf-title-kicker {
            display: table-cell;
            vertical-align: bottom;
        }

        .pdf-title-kicker {
            width: 27%;
            padding-bottom: .5mm;
            color: #64748b;
            font-size: 8px;
            font-weight: bold;
            letter-spacing: .8px;
            text-align: right;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .pdf-title-row h2 {
            margin: 0;
            color: #43505f;
            font-size: 16px;
            font-weight: bold;
            letter-spacing: .2px;
            text-transform: uppercase;
        }

        .pdf-title-row p {
            max-width: 135mm;
            margin: 1mm 0 0;
            color: #64748b;
            font-size: 8px;
        }

        .pdf-filter-grid {
            padding: 2mm 0;
            border-bottom: 1px dashed #333333;
            page-break-inside: avoid;
        }

        .pdf-filter-row {
            display: table;
            width: 100%;
            table-layout: fixed;
        }

        .pdf-filter {
            display: table-cell;
            width: 33.333%;
            padding-right: 4mm;
            text-align: left;
            vertical-align: top;
        }

        .pdf-filter:last-child { padding-right: 0; }

        .pdf-filter-label {
            margin-right: 3mm;
            color: #64748b;
        }

        .pdf-filter-value {
            color: #43505f;
            font-weight: bold;
        }

        .pdf-report-section {
            margin: 5mm 0 0;
        }

        .pdf-report-section-title {
            display: table;
            width: 100%;
            margin: 0 0 1.5mm;
            padding: 1.5mm 2mm;
            border-left: 3px solid {{ $primaryColor }};
            background: {{ $primaryLighter }};
            page-break-after: avoid;
        }

        .pdf-report-section-title h2,
        .pdf-report-section-title p {
            display: table-cell;
            margin: 0;
            vertical-align: middle;
        }

        .pdf-report-section-title h2 {
            color: #111111;
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
        }

        .pdf-report-section-title p {
            width: 27%;
            color: #64748b;
            font-size: 7px;
            text-align: right;
        }

        .pdf-summary {
            display: table;
            width: 100%;
            margin: 3mm 0;
            border: 1px solid #e2e8f0;
            background: #f8fafc;
            table-layout: fixed;
            page-break-inside: avoid;
        }

        .pdf-summary-item {
            display: table-cell;
            width: 20%;
            min-width: 0;
            padding: 1.8mm 2mm;
            border-right: 1px solid #e2e8f0;
            vertical-align: top;
        }

        .pdf-summary-item:last-child { border-right: 0; }

        .pdf-summary-item span,
        .pdf-summary-item strong,
        .pdf-summary-item small {
            display: block;
            overflow-wrap: anywhere;
        }

        .pdf-summary-item span {
            color: #64748b;
            font-size: 7px;
            font-weight: bold;
            text-transform: uppercase;
        }

        .pdf-summary-item strong {
            margin-top: .7mm;
            color: #43505f;
            font-size: 11px;
            font-weight: bold;
        }

        /* Amounts only break at spaces, never inside "Rs 1,234,567.00". */
        .pdf-summary-item strong {
            overflow-wrap: normal;
            word-wrap: normal;
        }

        .pdf-summary-item strong.is-sm { font-size: 9px; }

        .pdf-summary-item strong.is-xs { font-size: 7.5px; }

        .pdf-summary-item small {
            margin-top: .4mm;
            color: #64748b;
            font-size: 7px;
        }

        .pdf-report-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            page-break-inside: auto;
        }

        .pdf-report-table thead {
            display: table-header-group;
        }

        .pdf-report-table tfoot {
            display: table-row-group;
        }

        .pdf-report-table tr {
            page-break-inside: avoid;
        }

        .pdf-report-table th,
        .pdf-report-table td {
            padding: 1.25mm 1.2mm;
            border: 1px solid #e2e8f0;
            overflow-wrap: anywhere;
            text-align: left;
            vertical-align: top;
        }

        .pdf-report-table th {
            background: {{ $primaryColor }};
            color: {{ $primaryForeground ?? '#FFFFFF' }};
            font-size: 8px;
            font-weight: bold;
        }

        .pdf-report-table td {
            background: #ffffff;
            color: #43505f;
            font-size: 8px;
        }

        .pdf-report-table tbody tr:nth-child(even) td {
            background: #f1f5f9;
        }

        .pdf-report-table tbody tr:nth-child(odd) td.pdf-primary-column {
            background: {{ $primaryLighter }};
        }

        .pdf-report-table tbody tr:nth-child(even) td.pdf-primary-column {
            background: {{ $primaryLight }};
        }

        .pdf-report-table .pdf-primary-column {
            font-weight: bold;
        }

        .pdf-report-table .pdf-number {
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .pdf-report-table .pdf-empty {
            padding: 8mm 2mm;
            color: #64748b;
            text-align: center;
        }

        .pdf-report-table .pdf-total-row td {
            border-color: {{ $primaryColor }};
            background: {{ $primaryLight }};
            color: #43505f;
            font-weight: bold;
        }

        /*
         * The heavy display face. Chrome prints weight 800 as Arial Black, which
         * the PDF renderer cannot use (it is not on servers and cannot be
         * shipped), so both the browser print and this PDF use the bundled
         * Archivo Black (resources/fonts, SIL OFL) for the same elements.
         */
        @font-face {
            font-family: 'Report Heavy';
            font-style: normal;
            font-weight: normal;
            src: url('{{ str_replace(DIRECTORY_SEPARATOR, '/', resource_path('fonts/ArchivoBlack-Regular.ttf')) }}') format('truetype');
        }

        .pdf-brand h1,
        .pdf-title-row h2,
        .pdf-title-kicker,
        .pdf-report-section-title h2,
        .pdf-summary-item strong,
        .pdf-report-table th,
        .pdf-report-table .pdf-total-row td {
            font-family: 'Report Heavy', Helvetica, sans-serif;
            font-weight: normal;
        }

        /* ---- Generic report document (reports/pdf/document.blade.php) ---- */

        .pdf-report-table td { white-space: pre-line; }

        .pdf-report-table .pdf-number { white-space: pre; }

        .pdf-report-table .pdf-group-row td {
            background: #e2e8f0 !important;
            color: #111111;
            font-weight: bold;
            text-transform: uppercase;
        }

        .pdf-report-table .pdf-note-row td {
            padding: 4mm 2mm;
            background: #ffffff !important;
            color: #64748b;
            text-align: center;
        }

        .pdf-report-table .pdf-total-row td {
            background: {{ $primaryLight }} !important;
        }

        .pdf-report-table .pdf-grand-row td {
            border-color: {{ $primaryColor }};
            background: {{ $primaryColor }} !important;
            color: {{ $primaryForeground ?? '#FFFFFF' }};
        }

        .pdf-report-table .pdf-grand-row td {
            font-family: 'Report Heavy', Helvetica, sans-serif;
            font-weight: normal;
        }

        .pdf-summary + .pdf-summary {
            margin-top: -3mm;
            border-top: 0;
        }
    </style>
</head>
<body>
    <header class="pdf-page-header">
        <div class="pdf-brand">
            @if($logoDataUri)
                <img class="pdf-logo" src="{{ $logoDataUri }}" alt="">
            @endif
            <h1>{{ $businessName }}</h1>
            @if($branchLabel)
                <p>{{ $branchLabel }}</p>
            @endif
        </div>

        <div class="pdf-title-row">
            <div class="pdf-title-copy">
                <h2>{{ $documentTitle }}</h2>
                @if($documentDescription !== '')
                    <p>{{ $documentDescription }}</p>
                @endif
            </div>
            <span class="pdf-title-kicker">{{ $documentKicker }}</span>
        </div>

        {{-- Three filters per row, like the print's three-column grid. --}}
        <div class="pdf-filter-grid">
            @foreach(array_chunk($filters, 3) as $filterRow)
                <div class="pdf-filter-row">
                    @foreach(array_pad($filterRow, 3, null) as $filter)
                        <div class="pdf-filter">
                            @if($filter)
                                <span class="pdf-filter-label">{{ $filter['label'] }}</span>
                                <strong class="pdf-filter-value">{{ $filter['value'] }}</strong>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    </header>

    {{-- "Page X of Y" is stamped by App\Services\Reports\ReportPdfRenderer. --}}
    <main>
        @yield('content')
    </main>
</body>
</html>
