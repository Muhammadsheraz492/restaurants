<?php

namespace App\Http\Controllers\Api\V1\Catalogue;

use App\Http\Controllers\Controller;
use App\Models\MenuItemVariant;
use App\Services\BusinessDayService;
use App\Services\MenuService;
use App\Services\PricingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MenuController extends Controller
{
    public function __construct(protected MenuService $menu)
    {
    }

    /** The Redis-cached menu payload for the current tenant. */
    public function index(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        return response()->json($this->menu->forTenant($tenant));
    }

    /**
     * What each variant sells for RIGHT NOW, live price rules applied, keyed
     * by variant id. The menu above is cached and carries list prices; rules
     * turn on and off with the clock and the order type, so the till asks
     * here to price its cart the way the bill will.
     */
    public function prices(Request $request, PricingService $pricing, BusinessDayService $businessDays): JsonResponse
    {
        $data = $request->validate([
            'order_type' => ['sometimes', 'in:dine_in,takeaway,delivery,self_order'],
        ]);
        $user = $request->user();
        $branchId = $request->attributes->get('branch_id');
        $at = CarbonImmutable::now();

        $context = [
            'business_date' => $businessDays->businessDateFor($user->tenant_id, $branchId, $at),
            'at' => $at,
            'order_type' => $data['order_type'] ?? 'takeaway',
            'subtotal' => 0,
        ];

        $prices = MenuItemVariant::with('menuItem:id,category_id')
            ->where('is_active', true)
            ->get()
            ->mapWithKeys(fn (MenuItemVariant $v) => [(string) $v->id => $pricing->priceForVariant($v, $context)[0]]);

        return response()->json(['data' => $prices]);
    }
}
