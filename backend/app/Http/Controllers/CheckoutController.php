<?php

namespace App\Http\Controllers;

use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly CheckoutService $checkout,
    ) {}

    public function quote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'address_id' => ['required', 'integer'],
            'promotion_codes' => ['sometimes', 'array', 'max:2'],
            'promotion_codes.*' => ['required', 'string', 'max:64', 'distinct'],
        ]);

        return response()->json([
            'quote' => $this->checkout->quote(
                user: $request->user(),
                addressId: (int) $validated['address_id'],
                promotionCodes: $validated['promotion_codes'] ?? [],
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'address_id' => ['required', 'integer'],
            'payment_method' => ['required', 'string', 'in:cod,gcash'],
            'manager_override_location_id' => ['sometimes', 'integer'],
            'promotion_codes' => ['sometimes', 'array', 'max:2'],
            'promotion_codes.*' => ['required', 'string', 'max:64', 'distinct'],
        ]);

        $employee = $request->user()?->employee;
        $managerOverrideEmployeeId = null;
        if (isset($validated['manager_override_location_id'])) {
            if (! $employee) {
                abort(403, 'Only an authorized Manager may override location assignment.');
            }
            $managerOverrideEmployeeId = $employee->id;
        }

        $result = $this->checkout->checkout(
            user: $request->user(),
            addressId: (int) $validated['address_id'],
            method: $validated['payment_method'],
            managerOverrideLocationId: isset($validated['manager_override_location_id'])
                ? (int) $validated['manager_override_location_id']
                : null,
            managerOverrideEmployeeId: $managerOverrideEmployeeId,
            promotionCodes: $validated['promotion_codes'] ?? [],
        );

        return response()->json([
            'order' => $result,
        ], 201);
    }
}
