<?php

namespace App\Http\Controllers;

use App\Models\DeliveryAttempt;
use App\Models\DeliveryVerification;
use App\Models\Employee;
use App\Models\Order;
use App\Services\DeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeliveryController extends Controller
{
    public function __construct(
        private readonly DeliveryService $delivery,
    ) {}

    public function assignContractor(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'contractor_full_name' => ['required', 'string', 'max:150'],
            'contractor_mobile_number' => ['required', 'string', 'max:32'],
            'vehicle_type' => ['nullable', 'string', 'max:64'],
            'vehicle_plate_number' => ['nullable', 'string', 'max:32'],
        ]);
        $employee = $this->employee($request);

        return response()->json([
            'delivery' => $this->delivery->assignContractor(
                (int) $order->id,
                $employee,
                $validated,
            ),
        ], 201);
    }

    public function recordPickup(Request $request, DeliveryAttempt $deliveryAttempt): JsonResponse
    {
        return response()->json([
            'delivery' => $this->delivery->recordPickup(
                (int) $deliveryAttempt->id,
                $this->employee($request),
            ),
        ]);
    }

    public function recordOutcome(Request $request, DeliveryAttempt $deliveryAttempt): JsonResponse
    {
        $validated = $request->validate([
            'outcome' => ['required', 'in:successful,failed'],
            'failure_reason' => ['required_if:outcome,failed', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json([
            'delivery' => $this->delivery->recordOutcome(
                (int) $deliveryAttempt->id,
                $this->employee($request),
                $validated['outcome'],
                $validated['failure_reason'] ?? null,
            ),
        ]);
    }

    public function verifyReceipt(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'verification_type' => ['required', 'in:customer_confirmed,proof_provided'],
            'contact_method' => ['required_if:verification_type,customer_confirmed', 'nullable', 'string', 'max:64'],
        ]);
        $employee = $this->employee($request);

        if ($validated['verification_type'] === 'customer_confirmed') {
            $result = $this->delivery->recordCustomerConfirmation(
                (int) $order->id,
                $employee,
                $validated['contact_method'],
            );
        } else {
            $result = $this->delivery->recordProofProvided((int) $order->id, $employee);
        }

        return response()->json(['delivery_verification' => $result], 201);
    }

    public function reviewProof(Request $request, DeliveryVerification $deliveryVerification): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json([
            'review' => $this->delivery->reviewProof(
                (int) $deliveryVerification->id,
                $this->employee($request),
                $validated['decision'],
                $validated['reason'] ?? null,
            ),
        ]);
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee && $employee->terminated_at === null,
            403,
            'An active employee account is required.',
        );

        return $employee;
    }
}
