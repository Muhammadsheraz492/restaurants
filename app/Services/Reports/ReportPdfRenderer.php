<?php

namespace App\Services\Reports;

use App\Models\Branch;
use App\Services\BrandingService;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders report PDFs in the same letterhead and paper layout as the browser
 * print (resources/js/components/print). Every report PDF goes through here so
 * the branding, colours, margins and page numbers stay identical.
 */
class ReportPdfRenderer
{
    /** 1mm in points. */
    protected const MM = 2.8346;

    public function __construct(protected BrandingService $branding)
    {
    }

    /**
     * The letterhead and colour variables every report view expects.
     *
     * @return array<string, mixed>
     */
    public function letterhead(Request $request): array
    {
        $user = $request->user();
        $tenantBranding = $this->branding->branding($user->tenant_id);
        // The Appearance colour the signed-in user's app is painted in; the
        // browser print reads the same setting (resources/js/lib/printTheme.js).
        $primaryColor = $tenantBranding['primary_color'] ?? BrandingService::DEFAULT_PRIMARY;

        $branch = $request->attributes->get('branch');
        if (! $branch && $request->attributes->get('branch_id')) {
            $branch = Branch::withoutGlobalScopes()->find($request->attributes->get('branch_id'));
        }

        return [
            'businessName' => $tenantBranding['business_name'] ?? ($user->tenant?->name ?? config('app.name')),
            'branchLabel' => $branch?->name ?? ($user->canViewAllBranches() ? 'All branches' : 'All assigned branches'),
            'logoDataUri' => $this->logoDataUri($tenantBranding['logo_path'] ?? null),
            'primaryColor' => $primaryColor,
            'primaryLight' => $this->blendColor($primaryColor, '#FFFFFF', 0.88),
            'primaryLighter' => $this->blendColor($primaryColor, '#FFFFFF', 0.95),
            'primaryForeground' => $this->contrastColor($primaryColor),
        ];
    }

    /** Render a report view to A4 and send it as a download. */
    public function download(string $view, array $data, string $filename): Response
    {
        $pdf = Pdf::loadView($view, $data)->setPaper('a4', 'portrait');
        $pdf->render();

        // The page count is only known once the whole document is laid out,
        // so CSS counter(pages) prints 0. Stamp "Page X of Y" afterwards, in
        // the same spot as the browser print's @bottom-right margin box.
        $pdf->getDomPDF()->getCanvas()->page_script(
            function (int $pageNumber, int $pageCount, Canvas $canvas, FontMetrics $fontMetrics): void {
                $text = "Page {$pageNumber} of {$pageCount}";
                $font = $fontMetrics->getFont('Helvetica');
                $size = 5.25; // 7px
                $width = $fontMetrics->getTextWidth($text, $font, $size);
                $x = $canvas->get_width() - (10 * self::MM) - $width;
                $y = $canvas->get_height() - (4 * self::MM) - $size;
                $canvas->text($x, $y, $text, $font, $size, [0.392, 0.455, 0.545]);
            },
        );

        return $pdf->download(Str::finish($filename, '.pdf'));
    }

    /**
     * Lay KPI cards out as the browser print does (kpiSize() / sizeKpis() in
     * resources/js/lib/reportExport.js): a font step for long values, and no
     * line break between "Rs" and the amount.
     *
     * @param  array<int, array<string, mixed>>  $cards
     * @return array<int, array<string, mixed>>
     */
    public static function sizeKpis(array $cards): array
    {
        $perRow = max(1, min(count($cards), 5));
        $capacity = [1 => 80, 2 => 40, 3 => 26, 4 => 19, 5 => 15][$perRow];

        return array_map(function (array $card) use ($capacity): array {
            $value = (string) ($card['value'] ?? '');
            $length = mb_strlen($value);

            return [
                ...$card,
                'value' => preg_replace('/^Rs /', "Rs\u{00A0}", $value),
                'size' => $length <= $capacity ? '' : ($length <= $capacity * 1.35 ? 'sm' : 'xs'),
            ];
        }, array_values($cards));
    }

    public function blendColor(string $hex, string $target, float $amount): string
    {
        $hex = preg_replace('/[^0-9a-f]/i', '', $hex) ?: 'F2542D';
        $target = preg_replace('/[^0-9a-f]/i', '', $target) ?: 'FFFFFF';
        $rgb = array_map('hexdec', str_split(substr($hex, 0, 6), 2));
        $to = array_map('hexdec', str_split(substr($target, 0, 6), 2));
        $mixed = array_map(fn (int $value, int $index): int => (int) round($value + (($to[$index] ?? 255) - $value) * $amount), $rgb, array_keys($rgb));

        return '#'.strtoupper(implode('', array_map(fn (int $value): string => str_pad(dechex($value), 2, '0', STR_PAD_LEFT), $mixed)));
    }

    public function contrastColor(string $hex): string
    {
        $hex = preg_replace('/[^0-9a-f]/i', '', $hex) ?: 'F2542D';
        $rgb = array_map('hexdec', str_split(substr($hex, 0, 6), 2));
        $lightness = (($rgb[0] ?? 0) * 299 + ($rgb[1] ?? 0) * 587 + ($rgb[2] ?? 0) * 114) / 1000;

        return $lightness > 160 ? '#111827' : '#FFFFFF';
    }

    protected function logoDataUri(?string $path): ?string
    {
        if (! $path || str_contains($path, '..') || ! Str::startsWith(ltrim($path, '/'), 'branding/')) {
            return null;
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            return null;
        }

        $mime = $disk->mimeType($path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode($disk->get($path));
    }
}
