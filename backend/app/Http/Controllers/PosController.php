<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Order;
use App\Services\OrderLifecycleService;
use App\Services\PosOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PosController extends Controller
{
    public function __construct(
        private readonly PosOrderService $posOrders,
        private readonly OrderLifecycleService $lifecycle,
    ) {}

    public function locations(Request $request): JsonResponse
    {
        return response()->json([
            'locations' => $this->posOrders->locations($this->employee($request)),
        ]);
    }

    public function customers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'query' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        return response()->json([
            'customers' => $this->posOrders->customers(
                $this->employee($request),
                trim($validated['query']),
            ),
        ]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        return response()->json([
            'dashboard' => $this->posOrders->dashboard($this->employee($request)),
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['sometimes', Rule::in(['all', 'online', 'pos'])],
            'active_only' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'orders' => $this->posOrders->orders(
                $this->employee($request),
                $validated['channel'] ?? 'pos',
                $request->boolean('active_only'),
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'inventory_account_id' => ['required', 'integer', 'min:1'],
            'customer_profile_id' => ['nullable', 'integer', 'exists:customer_profiles,id'],
            'payment_method' => ['required', 'in:cash,gcash'],
            'cash_received' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ]);

        return response()->json([
            'order' => $this->posOrders->create(
                $this->employee($request),
                (int) $validated['inventory_account_id'],
                isset($validated['customer_profile_id'])
                    ? (int) $validated['customer_profile_id']
                    : null,
                $validated['items'],
                $validated['payment_method'],
                $validated['cash_received'] ?? null,
            ),
        ], 201);
    }

    public function cancelPendingGcash(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'order' => $this->lifecycle->cancelPosPendingGcash(
                (int) $order->id,
                $this->employee($request),
                trim($validated['reason']),
            ),
        ]);
    }

    public function voidCashOrder(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'cash_return_amount' => ['required', 'numeric', 'gt:0', 'regex:/^\\d{1,10}(?:\\.\\d{1,2})?$/'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $employee = $this->employee($request);

        return response()->json([
            'order' => $this->lifecycle->voidPosCashOrder(
                (int) $order->id,
                $employee,
                $validated['cash_return_amount'],
                trim($validated['reason']),
            ),
        ]);
    }

    public function recordCashReturn(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'cash_return_amount' => ['required', 'numeric', 'gt:0', 'regex:/^\\d{1,10}(?:\\.\\d{1,2})?$/'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $employee = $this->employee($request);

        return response()->json([
            'order' => $this->lifecycle->recordPosCashReturn(
                (int) $order->id,
                $employee,
                $validated['cash_return_amount'],
                trim($validated['reason']),
            ),
        ]);
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless($employee, 403, 'An employee account is required.');

        return $employee;
    }
}
