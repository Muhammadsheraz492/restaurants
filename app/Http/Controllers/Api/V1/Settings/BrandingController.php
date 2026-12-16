<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Services\BusinessDayService;
use App\Services\BrandingService;
use App\Services\ImageStorageService;
use App\Services\Printing\ReceiptLayout;
use App\Services\ReceiptRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Appearance: the restaurant's logo, the colours the whole app is painted in,
 * and the wording on the receipt.
 *
 * `preview` returns the receipt as layout directives so the screen can show the
 * real thing next to the fields being edited — the same directives the till
 * prints, so what an owner tweaks here is exactly what the guest is handed.
 */
class BrandingController extends Controller
{
    public function __construct(
        protected BrandingService $branding,
        protected ReceiptRenderer $receipts,
        protected ImageStorageService $images,
        protected BusinessDayService $businessDays,
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        $branchId = $request->attributes->get('branch_id');

        return response()->json([
            'data' => [
                'branding' => $this->branding->branding(),
                'receipt' => $this->branding->receipt(null, $branchId),
                'timezone' => $this->businessDays->timezoneFor($request->user()->tenant_id),
                'timezone_options' => BusinessDayService::timezoneOptions(),
                'defaults' => [
                    'primary_color' => BrandingService::DEFAULT_PRIMARY,
                    'accent_color' => BrandingService::DEFAULT_ACCENT,
                ],
            ],
        ]);
    }

    /** Save the logo and the theme colours. */
    public function updateBranding(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            // The colour is written into a CSS variable, so only a real hex
            // triple is accepted — never free text.
            'primary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'accent_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'logo_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'timezone' => ['sometimes', 'string', Rule::in(array_keys(BusinessDayService::timezoneOptions()))],
        ]);

        // A path is only accepted if it really is one of ours, so this endpoint
        // cannot be used to point the logo at an arbitrary file on the disk.
        if (array_key_exists('logo_path', $data) && $data['logo_path'] !== null) {
            abort_unless(
                str_starts_with($data['logo_path'], 'branding/'),
                422,
                'The logo must be uploaded through the image upload endpoint first.',
            );
        }

        $timezone = array_key_exists('timezone', $data)
            ? $this->businessDays->saveTimezone($request->user()->tenant_id, $data['timezone'])
            : $this->businessDays->timezoneFor($request->user()->tenant_id);

        return response()->json(['data' => [
            'branding' => $this->branding->saveBranding($data),
            'timezone' => $timezone,
        ]]);
    }

    /** Save the receipt wording. */
    public function updateReceipt(Request $request): JsonResponse
    {
        $data = $request->validate([
            'header_lines' => ['sometimes', 'array', 'max:5'],
            'header_lines.*' => ['nullable', 'string', 'max:60'],
            'footer' => ['sometimes', 'nullable', 'string', 'max:120'],
            'footer_lines' => ['sometimes', 'array', 'max:5'],
            'footer_lines.*' => ['nullable', 'string', 'max:120'],
            'show_logo' => ['sometimes', 'boolean'],
            'show_branch' => ['sometimes', 'boolean'],
            'show_address' => ['sometimes', 'boolean'],
            'show_phone' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => ['receipt' => $this->branding->saveReceipt($data,
            $request->attributes->get('branch_id'),
        )]]);
    }

    /** Put the colours back to the shipped palette. */
    public function resetColours(): JsonResponse
    {
        return response()->json(['data' => ['branding' => $this->branding->resetColours()]]);
    }

    /**
     * The receipt as it will print, drawn from the SAMPLE order.
     *
     * It used to preview the tenant's most recent completed sale. That put a
     * real customer's name, phone and basket on a settings screen, and it made
     * the preview a moving target: whether a line wrapped, whether the credit
     * box appeared, whether tax showed at all depended on whatever happened to
     * be sold last. The sample is fixed and exercises every block — add-ons, a
     * half-and-half, a discount, tax — so what is being judged here is the
     * layout rather than the lunch rush.
     */
    public function preview(Request $request): JsonResponse
    {
        $branchId = $request->attributes->get('branch_id');

        $branch = $branchId
            ? \App\Models\Branch::find($branchId)
            : \App\Models\Branch::orderBy('id')->first();

        return response()->json([
            'data' => [
                'directives' => app(ReceiptLayout::class)->build($this->receipts->sample($branch)),
                'source' => 'sample receipt',
            ],
        ]);
    }
}