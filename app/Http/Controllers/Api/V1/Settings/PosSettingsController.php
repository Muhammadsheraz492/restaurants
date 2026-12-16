<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Services\PosSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Till defaults every order follows — see PosSettingsService. */
class PosSettingsController extends Controller
{
    public function __construct(protected PosSettingsService $pos)
    {
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => ['pos' => $this->pos->forTenant(
            $request->user()->tenant_id,
            $request->attributes->get('branch_id'),
        )]]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kitchen_dispatch' => ['sometimes', Rule::in(PosSettingsService::dispatchOptions())],
            'print_width_mm' => ['sometimes', 'integer', Rule::in(PosSettingsService::printWidthOptions())],
        ]);

        return response()->json(['data' => ['pos' => $this->pos->save(
            $data,
            $request->attributes->get('branch_id'),
        )]]);
    }
}
