<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Module;
use Illuminate\Http\JsonResponse;

/** The modules a plan is built from. Seeded from config/billing.php. */
class ModuleController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Module::ordered()->get()->map(fn (Module $m) => self::payload($m)),
        ]);
    }

    /** @return array<string, mixed> */
    public static function payload(Module $m): array
    {
        return [
            'id' => $m->id,
            'slug' => $m->slug,
            'name' => $m->name,
            'description' => $m->description,
            'icon' => $m->icon,
            'is_core' => $m->is_core,
            'is_active' => $m->is_active,
            'sort_order' => $m->sort_order,
        ];
    }
}
