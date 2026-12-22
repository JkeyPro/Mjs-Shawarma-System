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
        ]);

        return response()->json([
            'quote' => $this->checkout->quote(
                user: $request->user(),
                addressId: (int) $validated['address_id'],
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'address_id' => ['required', 'integer'],
            'payment_method' => ['required', 'string', 'in:cod,gcash'],
            'selected_inventory_account_id' => ['sometimes', 'integer', 'min:1'],
            'selected_location_id' => ['sometimes', 'integer'],
            'manager_override_location_id' => ['sometimes', 'integer'],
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
            customerSelectedLocationId: isset($validated['selected_location_id'])
                ? (int) $validated['selected_location_id']
                : null,
            managerOverrideLocationId: isset($validated['manager_override_location_id'])
                ? (int) $validated['manager_override_location_id']
                : null,
            managerOverrideEmployeeId: $managerOverrideEmployeeId,
            customerSelectedInventoryAccountId: isset($validated['selected_inventory_account_id'])
                ? (int) $validated['selected_inventory_account_id']
                : null,
        );

        return response()->json([
            'order' => $result,
        ], 201);
    }
}
