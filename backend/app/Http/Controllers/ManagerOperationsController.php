<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Order;
use App\Models\Refund;
use App\Services\ManagerOrderAssignmentService;
use Carbon\CarbonImmutable;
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

        $filters = $request->validate([
            'mobile_cart_id' => ['nullable', 'integer', 'exists:mobile_carts,id'],
            'period' => ['nullable', Rule::in(['today', 'week', 'month', 'monthly', 'yearly', 'custom'])],
            'month' => ['nullable', 'date_format:Y-m'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $mobileCartId = $filters['mobile_cart_id'] ?? null;
        $period = $filters['period'] ?? 'today';
        $now = CarbonImmutable::now('Asia/Manila');
        $currentYear = (int) $now->format('Y');

        [$from, $to, $grouping, $periodLabel] = match ($period) {
            'today' => [$now->startOfDay(), $now->startOfDay()->addDay(), 'hour', 'Today'],
            'week' => [$now->startOfWeek(), $now->startOfWeek()->addWeek(), 'day', 'This week'],
            'month' => [$now->startOfMonth(), $now->startOfMonth()->addMonth(), 'day', 'This month'],
            'monthly' => [
                CarbonImmutable::createFromFormat('!Y-m-d', ($filters['month'] ?? $now->format('Y-m')).'-01', 'Asia/Manila'),
                CarbonImmutable::createFromFormat('!Y-m-d', ($filters['month'] ?? $now->format('Y-m')).'-01', 'Asia/Manila')->addMonth(),
                'day',
                'Monthly',
            ],
            'yearly' => [
                CarbonImmutable::create($filters['year'] ?? $currentYear, 1, 1, 0, 0, 0, 'Asia/Manila'),
                CarbonImmutable::create(($filters['year'] ?? $currentYear) + 1, 1, 1, 0, 0, 0, 'Asia/Manila'),
                'month',
                'Yearly',
            ],
            'custom' => (function () use ($filters, $now): array {
                $from = CarbonImmutable::parse($filters['from'] ?? $now->toDateString(), 'Asia/Manila')->startOfDay();
                $to = CarbonImmutable::parse($filters['to'] ?? $filters['from'] ?? $now->toDateString(), 'Asia/Manila')->addDay()->startOfDay();

                return [$from, $to, $from->diffInDays($to) > 62 ? 'month' : 'day', 'Custom range'];
            })(),
        };
        $queryEnd = $period === 'today' ? min($to->getTimestamp(), $now->getTimestamp()) : $to->getTimestamp();
        $queryEnd = CarbonImmutable::createFromTimestamp($queryEnd, 'Asia/Manila');
        $displayTo = $period === 'today' ? $now->startOfHour()->addHour() : $to;
        $fromUtc = $from->utc();
        $toUtc = $queryEnd->utc();

        $salesBase = fn (CarbonImmutable $startUtc, CarbonImmutable $endUtc) => DB::table('orders')
            ->join('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.status', 'completed')
            ->where('orders.payment_status', 'paid')
            ->where('payments.status', 'paid')
            ->where('orders.completed_at', '>=', $startUtc)
            ->where('orders.completed_at', '<', $endUtc)
            ->when($mobileCartId !== null, fn ($query) => $query->where('orders.assigned_mobile_cart_id', $mobileCartId));

        $orderCounts = Order::query()
            ->when($mobileCartId !== null, fn (Builder $query) => $query->where('assigned_mobile_cart_id', $mobileCartId))
            ->selectRaw("COUNT(*) FILTER (WHERE payment_status = 'pending_verification') AS pending")
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'delivery_failed') AS delivery")
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'confirmed') AS confirmed")
            ->first();

        $totalSales = (float) $salesBase($fromUtc, $toUtc)->sum('orders.final_total_snapshot');
        $totalOrders = (int) $salesBase($fromUtc, $toUtc)->count('orders.id');
        $previousDuration = $from->diffInSeconds($to);
        $previousFrom = $from->subSeconds($previousDuration);
        $previousSales = (float) $salesBase($previousFrom->utc(), $fromUtc)->sum('orders.final_total_snapshot');
        $salesByBucket = match ($grouping) {
            'hour' => $salesBase($fromUtc, $toUtc)
                ->selectRaw("date_trunc('hour', orders.completed_at AT TIME ZONE 'Asia/Manila') AS sale_bucket, COUNT(*)::bigint AS order_count, SUM(orders.final_total_snapshot)::text AS total_sales_php")
                ->groupByRaw("date_trunc('hour', orders.completed_at AT TIME ZONE 'Asia/Manila')")
                ->orderBy('sale_bucket')->get(),
            'day' => $salesBase($fromUtc, $toUtc)
                ->selectRaw("DATE(orders.completed_at AT TIME ZONE 'Asia/Manila') AS sale_bucket, COUNT(*)::bigint AS order_count, SUM(orders.final_total_snapshot)::text AS total_sales_php")
                ->groupByRaw("DATE(orders.completed_at AT TIME ZONE 'Asia/Manila')")
                ->orderBy('sale_bucket')->get(),
            default => $salesBase($fromUtc, $toUtc)
                ->selectRaw("date_trunc('month', orders.completed_at AT TIME ZONE 'Asia/Manila')::date AS sale_bucket, COUNT(*)::bigint AS order_count, SUM(orders.final_total_snapshot)::text AS total_sales_php")
                ->groupByRaw("date_trunc('month', orders.completed_at AT TIME ZONE 'Asia/Manila')::date")
                ->orderBy('sale_bucket')->get(),
        };

        $bucketValues = collect($salesByBucket)->keyBy(fn (object $row): string => (string) $row->sale_bucket);
        $salesByPeriod = collect();
        $cursor = $from;
        while ($cursor < $displayTo) {
            $key = match ($grouping) {
                'hour' => $cursor->format('Y-m-d H:00:00'),
                'day' => $cursor->toDateString(),
                default => $cursor->format('Y-m-01'),
            };
            $row = $bucketValues->get($key);
            $salesByPeriod->push([
                'bucket' => $key,
                'label' => match ($grouping) {
                    'hour' => $cursor->format('g A'),
                    'day' => $cursor->format('M j'),
                    default => $cursor->format('M Y'),
                },
                'total_sales_php' => (string) ($row->total_sales_php ?? '0.00'),
                'order_count' => (int) ($row->order_count ?? 0),
            ]);
            $cursor = match ($grouping) {
                'hour' => $cursor->addHour(),
                'day' => $cursor->addDay(),
                default => $cursor->addMonth(),
            };
        }
        $highest = $salesByPeriod->sortByDesc(fn (array $row): float => (float) $row['total_sales_php'])->first();
        $growth = $previousSales > 0 ? (($totalSales - $previousSales) / $previousSales) * 100 : null;

        return response()->json([
            'counts' => [
                'pending' => (int) $orderCounts->pending,
                'delivery' => (int) $orderCounts->delivery,
                'confirmed' => (int) $orderCounts->confirmed,
                'refunds' => (int) Refund::query()->where('status', 'requested')->count(),
            ],
            'summary' => [
                'total_orders' => (int) $totalOrders,
                'total_sales_php' => number_format($totalSales, 2, '.', ''),
                'average_order_php' => number_format($totalOrders > 0 ? $totalSales / $totalOrders : 0, 2, '.', ''),
                'highest_sales_bucket' => $highest['bucket'] ?? null,
                'highest_sales_php' => $highest['total_sales_php'] ?? '0.00',
                'previous_total_sales_php' => number_format($previousSales, 2, '.', ''),
                'revenue_growth_percent' => $growth === null ? null : number_format($growth, 2, '.', ''),
                'selected_mobile_cart_id' => $mobileCartId,
                'period' => $period,
                'period_label' => $periodLabel,
                'from' => $from->toDateString(),
                'to' => $to->subDay()->toDateString(),
                'grouping' => $grouping,
                'sales_by_period' => $salesByPeriod->values()->all(),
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
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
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
            ->when(isset($filters['from']), fn (Builder $query) => $query->where(
                'submitted_at',
                '>=',
                CarbonImmutable::parse($filters['from'], 'Asia/Manila')->startOfDay()->utc(),
            ))
            ->when(isset($filters['to']), fn (Builder $query) => $query->where(
                'submitted_at',
                '<',
                CarbonImmutable::parse($filters['to'], 'Asia/Manila')->addDay()->startOfDay()->utc(),
            ))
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
