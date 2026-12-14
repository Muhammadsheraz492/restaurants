{{--
    Server PDF of an export document (resources/js/lib/reportExport.js).
    Mirrors resources/js/components/print/ReportPrintDocument.vue; keep the two in step.
--}}
@extends('reports.pdf.base')

@section('content')
    @foreach($sections as $section)
        <section class="pdf-report-section">
            <div class="pdf-report-section-title">
                <h2>{{ $section['title'] }}</h2>
                <p>{{ $section['meta'] }}</p>
            </div>

            @if(!empty($section['summary']))
                {{-- Up to five KPI boxes share a row, like the print's grid. --}}
                @php($perRow = min(count($section['summary']), 5))
                @foreach(array_chunk($section['summary'], 5) as $summaryRow)
                    <div class="pdf-summary">
                        @foreach($summaryRow as $card)
                            <div class="pdf-summary-item" style="width: {{ 100 / $perRow }}%;">
                                <span>{{ $card['label'] }}</span>
                                <strong class="{{ !empty($card['size']) ? 'is-'.$card['size'] : '' }}">{{ $card['value'] }}</strong>
                                @if(!empty($card['sub']))
                                    <small>{{ $card['sub'] }}</small>
                                @endif
                            </div>
                        @endforeach
                        @for($blank = count($summaryRow); $blank < $perRow; $blank++)
                            <div class="pdf-summary-item" style="width: {{ 100 / $perRow }}%; border-right: 0;"></div>
                        @endfor
                    </div>
                @endforeach
            @endif

            <table class="pdf-report-table">
                <thead>
                    <tr>
                        @foreach($section['columns'] as $index => $column)
                            <th style="width: {{ $column['width'] }}%;" class="{{ $column['numeric'] ? 'pdf-number' : '' }} {{ $index === 0 ? 'pdf-primary-column' : '' }}">{{ $column['label'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($section['rows'] as $row)
                        <tr class="{{ $row['type'] === 'row' ? '' : 'pdf-'.$row['type'].'-row' }}">
                            @foreach($row['cells'] as $index => $cell)
                                <td
                                    @if($cell['colspan'] > 1) colspan="{{ $cell['colspan'] }}" @endif
                                    class="{{ $cell['numeric'] ? 'pdf-number' : '' }} {{ $row['type'] === 'row' && $index === 0 ? 'pdf-primary-column' : '' }}"
                                >{{ $cell['text'] }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endforeach
@endsection
