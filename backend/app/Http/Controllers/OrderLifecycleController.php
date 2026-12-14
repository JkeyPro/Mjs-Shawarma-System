<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Order;
use App\Services\OrderLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderLifecycleController extends Controller
{
    public function __construct(
        private readonly OrderLifecycleService $lifecycle,
    ) {}

    public function updateStatus(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:preparing,ready,completed'],
        ]);
        $employee = $this->employee($request);

        return response()->json([
            'order' => $this->lifecycle->updatePreparationStatus(
                (int) $order->id,
                $employee,
                $validated['status'],
            ),
        ]);
    }

    public function cancelAsCustomer(Request $request, Order $order): JsonResponse
    {
        return response()->json([
            'order' => $this->lifecycle->cancelByCustomer(
                (int) $order->id,
                $request->user(),
            ),
        ]);
    }

    public function cancelAsManager(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'order' => $this->lifecycle->cancelByManager(
                (int) $order->id,
                $this->employee($request),
                $validated['reason'],
            ),
        ]);
    }

    public function configureGcashDeadline(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'minutes' => ['required', 'integer', 'min:1'],
        ]);
        $employee = $this->employee($request);
        abort_unless(
            $employee->terminated_at === null && $employee->hasRole('manager'),
            403,
        );
        $this->lifecycle->configureGcashDeadline((int) $validated['minutes']);

        return response()->json(['updated' => true]);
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
