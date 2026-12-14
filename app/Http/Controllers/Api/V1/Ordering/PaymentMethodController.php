<?php

namespace App\Http\Controllers\Api\V1\Ordering;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Services\DeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentMethodController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Restaurants set up before cash on delivery existed get the tender
        // the first time a till asks for the list.
        PaymentMethod::firstOrCreate(
            ['tenant_id' => $request->user()->tenant_id, 'code' => DeliveryService::METHOD_COD],
            ['name' => 'Cash on delivery', 'opens_drawer' => false, 'is_active' => true, 'sort_order' => 4],
        );

        $methods = PaymentMethod::orderBy('sort_order')->orderBy('name')->get();

        return response()->json(['data' => $methods->map(fn (PaymentMethod $m) => $this->payload($m))]);
    }

    public function store(Request $request): JsonResponse
    {
        $method = PaymentMethod::create($this->validateData($request));

        return response()->json(['data' => $this->payload($method)], 201);
    }

    public function update(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $paymentMethod->update($this->validateData($request, $paymentMethod));

        return response()->json(['data' => $this->payload($paymentMethod)]);
    }

    public function destroy(PaymentMethod $paymentMethod): JsonResponse
    {
        $paymentMethod->delete();

        return response()->json(['message' => 'Payment method deleted.']);
    }

    protected function validateData(Request $request, ?PaymentMethod $method = null): array
    {
        $required = $method ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'code' => [$required, 'string', 'max:64', Rule::unique('payment_methods', 'code')->where('tenant_id', $request->user()->tenant_id)->ignore($method?->id)],
            'opens_drawer' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:99999'],
        ]);
    }

    protected function payload(PaymentMethod $m): array
    {
        return [
            'id' => $m->id,
            'name' => $m->name,
            'code' => $m->code,
            'opens_drawer' => $m->opens_drawer,
            'is_active' => $m->is_active,
            'sort_order' => $m->sort_order,
        ];
    }
}
