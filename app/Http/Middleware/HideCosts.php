<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blanks the money on a recipe or stock screen for a role without "Costs &
 * margins": a cook sees what goes into a dish and what is on the shelf, not
 * what it sells for, what it costs or what the stock is worth.
 *
 * Only numbers are blanked, at any depth — a field named `value` that holds a
 * dropdown option's text is left alone.
 */
class HideCosts
{
    public const KEYS = [
        'price', 'selling_price', 'food_cost', 'food_cost_percent', 'margin', 'line_cost',
        'average_food_cost', 'cost_per_base_unit', 'unit_cost', 'value', 'total_value',
        'expired_value', 'in_value', 'out_value', 'net_value',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $response instanceof JsonResponse || $request->user()?->can('catalogue.costs.view')) {
            return $response;
        }

        $data = $response->getData(true);
        if (is_array($data)) {
            $response->setData($this->blank($data));
        }

        return $response;
    }

    protected function blank(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->blank($value);
            } elseif (is_string($key) && in_array($key, self::KEYS, true) && (is_int($value) || is_float($value))) {
                $data[$key] = null;
            }
        }

        return $data;
    }
}
