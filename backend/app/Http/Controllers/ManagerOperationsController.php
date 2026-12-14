<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Order;
use App\Models\Refund;
use App\Services\ManagerOrderAssignmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManagerOperationsController extends Controller
{
    public function __construct(
        private readonly ManagerOrderAssignmentService $orderAssignments,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $this->manager($request);

        $orderCounts = Order::query()
            ->selectRaw("COUNT(*) FILTER (WHERE payment_status = 'pending_verification') AS pending")
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'delivery_failed') AS delivery")
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'confirmed') AS confirmed")
            ->first();

        return response()->json([
            'counts' => [
                'pending' => (int) $orderCounts->pending,
                'delivery' => (int) $orderCounts->delivery,
                'confirmed' => (int) $orderCounts->confirmed,
                'refunds' => (int) Refund::query()->where('status', 'requested')->count(),
            ],
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        $this->manager($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([
                'pending_payment',
                'confirmed',
                'preparing',
                'ready',
                'out_for_delivery',
                'delivery_failed',
                'completed',
                'cancelled',
                'expired',
            ])],
            'channel' => ['nullable', Rule::in(['online', 'pos'])],
            'payment_status' => ['nullable', Rule::in([
                'unpaid',
                'pending_verification',
                'paid',
                'rejected',
                'cancelled',
                'refunded',
                'partially_refunded',
            ])],
            'search' => ['nullable', 'string', 'max:128'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $orders = Order::query()
            ->with([
                'customerProfile:id,full_name,mobile_number',
                'assignedLocation:id,name,location_code',
                'assignedMobileCart:id,asset_code',
                'items:id,order_id,product_name_snapshot,unit_price_snapshot,quantity,line_total_snapshot',
                'payment:id,order_id,method,status,original_amount,remaining_refundable_amount',
                'payment.attempts:id,payment_id,order_id,method,status,submitted_amount,gcash_reference,submitted_by_employee_id,submitted_at,reviewed_by_employee_id,reviewed_at,rejection_reason',
                'deliveryAttempts.contractorAssignment',
                'deliveryVerifications.review',
                'customerAddress:id,recipient_full_name,recipient_mobile_number,full_address,barangay_id,landmark,delivery_instructions',
                'customerAddress.barangay:id,name',
                'statusHistory',
                'assignmentHistory',
            ])
            ->when(
                isset($filters['status']),
                fn (Builder $query) => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['channel']),
                fn (Builder $query) => $query->where('order_channel', $filters['channel']),
            )
            ->when(
                isset($filters['payment_status']),
                fn (Builder $query) => $query->where('payment_status', $filters['payment_status']),
            )
            ->when(isset($filters['search']), function (Builder $query) use ($filters): void {
                $search = trim($filters['search']);
                $query->where(function (Builder $nested) use ($search): void {
                    $nested->where('order_number', 'ilike', '%'.$search.'%')
                        ->orWhereHas('customerProfile', function (Builder $customer) use ($search): void {
                            $customer->where('full_name', 'ilike', '%'.$search.'%')
                                ->orWhere('mobile_number', 'like', '%'.$search.'%');
                        });
                });
            })
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        return response()->json(['orders' => $orders]);
    }

    public function reassignOrder(Request $request, int $order): JsonResponse
    {
        $manager = $this->manager($request);
        $validated = $request->validate([
            'inventory_account_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'assignment' => $this->orderAssignments->reassign(
                $order,
                $manager,
                (int) $validated['inventory_account_id'],
                $validated['reason'],
            ),
        ]);
    }

    public function refunds(Request $request): JsonResponse
    {
        $this->manager($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([
                'requested',
                'approved',
                'rejected',
                'processing',
                'refunded',
                'failed',
            ])],
            'search' => ['nullable', 'string', 'max:128'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $refunds = Refund::query()
            ->with([
                'order:id,order_number,order_channel,customer_profile_id,assigned_location_id,assigned_mobile_cart_id,status,payment_status,final_total_snapshot',
                'order.customerProfile:id,full_name,mobile_number',
                'events',
            ])
            ->when(
                isset($filters['status']),
                fn (Builder $query) => $query->where('status', $filters['status']),
            )
            ->when(isset($filters['search']), function (Builder $query) use ($filters): void {
                $search = trim($filters['search']);
                $query->whereHas('order', fn (Builder $order) => $order
                    ->where('order_number', 'ilike', '%'.$search.'%')
                    ->orWhereHas('customerProfile', fn (Builder $customer) => $customer
                        ->where('full_name', 'ilike', '%'.$search.'%')));
            })
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        return response()->json(['refunds' => $refunds]);
    }

    public function settings(Request $request): JsonResponse
    {
        $this->manager($request);
        $settings = DB::table('app_settings')
            ->whereIn('key', [
                'minimum_order_enabled',
                'minimum_order_amount',
                'gcash_payment_deadline_minutes',
                'gcash_display_name',
                'gcash_mobile_number',
            ])
            ->pluck('value', 'key');

        return response()->json([
            'minimum_order_enabled' => $settings->get('minimum_order_enabled') === 'true',
            'minimum_order_amount' => $settings->get('minimum_order_amount', '0.00'),
            'gcash_payment_deadline_minutes' => $settings->get('gcash_payment_deadline_minutes'),
            'gcash_display_name' => $settings->get('gcash_display_name'),
            'gcash_mobile_number' => $settings->get('gcash_mobile_number'),
        ]);
    }

    public function updateMinimumOrder(Request $request): JsonResponse
    {
        $this->manager($request);
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'amount' => ['required', 'numeric', 'decimal:2', 'min:0', 'max:9999999999.99'],
        ]);
        if ($validated['enabled'] && $this->moneyToCents((string) $validated['amount']) <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'An enabled minimum order amount must be greater than zero.',
            ]);
        }

        DB::transaction(function () use ($validated): void {
            $now = now();
            $settings = [
                'minimum_order_enabled' => $validated['enabled'] ? 'true' : 'false',
                'minimum_order_amount' => $this->normalizeMoney((string) $validated['amount']),
            ];
            foreach ($settings as $key => $value) {
                DB::table('app_settings')->updateOrInsert(
                    ['key' => $key],
                    [
                        'value' => $value,
                        'updated_at' => $now,
                    ],
                );
            }
        });

        return response()->json([
            'updated' => true,
            'minimum_order_enabled' => (bool) $validated['enabled'],
            'minimum_order_amount' => $this->normalizeMoney((string) $validated['amount']),
        ]);
    }

    public function updateGcashInstructions(Request $request): JsonResponse
    {
        $this->manager($request);
        $validated = $request->validate([
            'display_name' => ['required', 'string', 'max:150'],
            'mobile_number' => ['required', 'string', 'max:32'],
        ]);
        $displayName = trim($validated['display_name']);
        $mobileNumber = trim($validated['mobile_number']);
        if ($displayName === '' || $mobileNumber === '') {
            throw ValidationException::withMessages([
                'display_name' => 'Enter the GCash account display name and mobile number.',
            ]);
        }

        DB::transaction(function () use ($displayName, $mobileNumber): void {
            $now = now();
            foreach ([
                'gcash_display_name' => $displayName,
                'gcash_mobile_number' => $mobileNumber,
            ] as $key => $value) {
                DB::table('app_settings')->updateOrInsert(
                    ['key' => $key],
                    ['value' => $value, 'updated_at' => $now],
                );
            }
        });

        return response()->json(['updated' => true]);
    }

    private function manager(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee !== null
                && $employee->terminated_at === null
                && $employee->hasRole('manager'),
            403,
            'An active Manager account is required.',
        );

        return $employee;
    }

    private function moneyToCents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function normalizeMoney(string $amount): string
    {
        return number_format($this->moneyToCents($amount) / 100, 2, '.', '');
    }
}
