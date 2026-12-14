<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Order;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PosOrderService
{
    public function __construct(
        private readonly CartDeploymentLockCoordinator $deploymentLocks,
        private readonly NotificationService $notifications,
    ) {}

    public function locations(Employee $employee): array
    {
        $this->assertPosEmployee($employee);
        $assignedLocationIds = $employee->hasRole('manager')
            ? null
            : $employee->activeLocationAssignments()->pluck('location_id')->all();
        if ($assignedLocationIds === []) {
            return [];
        }

        $branches = DB::table('inventory_accounts as accounts')
            ->join('locations', 'locations.id', '=', 'accounts.location_id')
            ->whereNull('accounts.mobile_cart_id')
            ->whereNotNull('accounts.location_id')
            ->where('accounts.is_active', true)
            ->where('locations.status', 'active')
            ->when(
                $assignedLocationIds !== null,
                fn ($query) => $query->whereIn('locations.id', $assignedLocationIds),
            )
            ->get([
                'accounts.id as inventory_account_id',
                'locations.id as location_id',
                'locations.name as location_name',
                'locations.location_type',
                'locations.location_code',
            ])
            ->map(fn (object $row): array => [
                'inventory_account_id' => (int) $row->inventory_account_id,
                'location_id' => (int) $row->location_id,
                'location_name' => $row->location_name,
                'location_code' => $row->location_code,
                'location_type' => $row->location_type,
                'mobile_cart_id' => null,
                'mobile_cart_code' => null,
                'deployment_id' => null,
                'label' => $row->location_name,
            ]);

        $mobileCarts = DB::table('inventory_accounts as accounts')
            ->join('mobile_carts', 'mobile_carts.id', '=', 'accounts.mobile_cart_id')
            ->join('cart_deployments', function ($join): void {
                $join->on('cart_deployments.mobile_cart_id', '=', 'mobile_carts.id')
                    ->where('cart_deployments.status', '=', 'active')
                    ->where('cart_deployments.started_at', '<=', now())
                    ->where('cart_deployments.scheduled_end_at', '>=', now());
            })
            ->join('locations', 'locations.id', '=', 'cart_deployments.location_id')
            ->whereNull('accounts.location_id')
            ->where('accounts.is_active', true)
            ->where('mobile_carts.status', 'in_service')
            ->where('locations.status', 'active')
            ->when(
                $assignedLocationIds !== null,
                fn ($query) => $query->whereIn('locations.id', $assignedLocationIds),
            )
            ->get([
                'accounts.id as inventory_account_id',
                'locations.id as location_id',
                'locations.name as location_name',
                'locations.location_type',
                'locations.location_code',
                'mobile_carts.id as mobile_cart_id',
                'mobile_carts.asset_code as mobile_cart_code',
                'cart_deployments.id as deployment_id',
            ])
            ->map(fn (object $row): array => [
                'inventory_account_id' => (int) $row->inventory_account_id,
                'location_id' => (int) $row->location_id,
                'location_name' => $row->location_name,
                'location_code' => $row->location_code,
                'location_type' => $row->location_type,
                'mobile_cart_id' => (int) $row->mobile_cart_id,
                'mobile_cart_code' => $row->mobile_cart_code,
                'deployment_id' => (int) $row->deployment_id,
                'label' => $row->location_name.' — '.$row->mobile_cart_code,
            ]);

        return $branches
            ->concat($mobileCarts)
            ->sort(function (array $left, array $right): int {
                $locationComparison = $left['location_id'] <=> $right['location_id'];
                if ($locationComparison !== 0) {
                    return $locationComparison;
                }

                return ($left['mobile_cart_id'] ?? 0) <=> ($right['mobile_cart_id'] ?? 0);
            })
            ->values()
            ->all();
    }

    public function customers(Employee $employee, string $search): Collection
    {
        $this->assertPosEmployee($employee);
        $search = trim($search);
        if ($search === '') {
            throw ValidationException::withMessages([
                'query' => 'Enter a customer name, email, or mobile number to search.',
            ]);
        }

        return DB::table('customer_profiles')
            ->join('users', 'users.id', '=', 'customer_profiles.user_id')
            ->where(function ($query) use ($search): void {
                $query->where('customer_profiles.full_name', 'ilike', '%'.$search.'%')
                    ->orWhere('users.email', 'ilike', '%'.$search.'%')
                    ->orWhere('customer_profiles.mobile_number', 'like', '%'.$search.'%');
            })
            ->orderBy('customer_profiles.full_name')
            ->limit(20)
            ->get([
                'customer_profiles.id as customer_profile_id',
                'customer_profiles.full_name',
                'customer_profiles.mobile_number',
                'users.email',
            ]);
    }

    public function dashboard(Employee $employee): array
    {
        $this->assertPosEmployee($employee);
        $locationIds = $employee->hasRole('manager')
            ? null
            : $employee->activeLocationAssignments()->pluck('location_id');
        $today = Carbon::now('Asia/Manila')->startOfDay();
        $tomorrow = $today->copy()->addDay();

        $orders = Order::query()
            ->where('submitted_at', '>=', $today->copy()->setTimezone('UTC'))
            ->where('submitted_at', '<', $tomorrow->copy()->setTimezone('UTC'))
            ->when($locationIds !== null, fn ($query) => $query
                ->whereIn('assigned_location_id', $locationIds)
                ->whereHas('statusHistory', fn ($history) => $history
                    ->where('actor_employee_id', $employee->id)
                    ->where('reason', 'POS order submitted')))
            ->get(['status', 'payment_status', 'submitted_at', 'completed_at', 'final_total_snapshot']);

        $currentHour = Carbon::now('Asia/Manila')->hour;
        $hours = collect(range(0, $currentHour))->mapWithKeys(function (int $hour) use ($today): array {
            $date = $today->copy()->addHours($hour)->toDateString();
            $key = $today->copy()->addHours($hour)->format('Y-m-d H:00');

            return [$key => [
                'date' => $date,
                'hour' => $hour,
                'label' => $today->copy()->addHours($hour)->format('g A'),
                'sales_php' => '0.00',
                'orders' => 0,
            ]];
        });

        $salesOrders = $orders->filter(fn (Order $order): bool =>
            $order->status === 'completed' && $order->payment_status === 'paid' && $order->completed_at !== null
        );

        foreach ($salesOrders as $order) {
            $completedAt = Carbon::parse($order->completed_at)->setTimezone('Asia/Manila');
            $key = $completedAt->format('Y-m-d H:00');
            if (! $hours->has($key)) {
                continue;
            }

            $hour = $hours->get($key);
            $hour['sales_php'] = number_format((float) $hour['sales_php'] + (float) $order->final_total_snapshot, 2, '.', '');
            $hour['orders']++;
            $hours->put($key, $hour);
        }

        $totalSales = $salesOrders->sum(fn (Order $order): float => (float) $order->final_total_snapshot);
        $salesOrderCount = $salesOrders->count();

        return [
            'total_orders' => $orders->count(),
            'completed_orders' => $salesOrderCount,
            'active_orders' => $orders->whereNotIn('status', ['completed', 'cancelled', 'expired'])->count(),
            'date' => $today->toDateString(),
            'timezone' => 'Asia/Manila',
            'total_sales_php' => number_format($totalSales, 2, '.', ''),
            'average_order_php' => number_format($salesOrderCount > 0 ? $totalSales / $salesOrderCount : 0, 2, '.', ''),
            'series' => $hours->values()->all(),
        ];
    }

    public function create(
        Employee $employee,
        int $inventoryAccountId,
        ?int $customerProfileId,
        array $requestedItems,
        string $paymentMethod,
        ?string $cashReceived = null,
    ): array {
        $this->assertPosEmployee($employee);
        if (! in_array($paymentMethod, ['cash', 'gcash'], true)) {
            throw ValidationException::withMessages([
                'payment_method' => 'POS accepts cash or manual GCash only.',
            ]);
        }

        $candidate = collect($this->locations($employee))
            ->firstWhere('inventory_account_id', $inventoryAccountId);
        if (! $candidate) {
            throw ValidationException::withMessages([
                'inventory_account_id' => 'This inventory account is not eligible for your POS location.',
            ]);
        }

        $quantities = [];
        foreach ($requestedItems as $item) {
            $productId = (int) $item['product_id'];
            $quantity = (int) $item['quantity'];
            if ($quantity < 1 || $quantity > 2_147_483_647) {
                throw ValidationException::withMessages([
                    'items' => 'POS quantities must be positive whole numbers.',
                ]);
            }
            $quantities[$productId] = $quantity;
        }
        ksort($quantities, SORT_NUMERIC);

        return DB::transaction(function () use (
            $employee,
            $candidate,
            $customerProfileId,
            $quantities,
            $paymentMethod,
            $cashReceived,
        ): array {
            $this->lockLocationContext($candidate);

            if (! $employee->hasRole('manager')
                && ! $employee->isAssignedToLocation($candidate['location_id'])) {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'Your cashier location assignment is no longer active.',
                ]);
            }

            $account = DB::table('inventory_accounts')
                ->where('id', $candidate['inventory_account_id'])
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();
            if (! $account
                || (int) ($account->location_id ?? $candidate['location_id']) !== $candidate['location_id']
                || ($account->mobile_cart_id === null) !== ($candidate['mobile_cart_id'] === null)
                || ($candidate['mobile_cart_id'] !== null
                    && (int) $account->mobile_cart_id !== $candidate['mobile_cart_id'])) {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'The selected inventory account is no longer eligible.',
                ]);
            }

            if ($customerProfileId !== null
                && ! DB::table('customer_profiles')
                    ->where('id', $customerProfileId)
                    ->lockForUpdate()
                    ->exists()) {
                throw ValidationException::withMessages([
                    'customer_profile_id' => 'The selected customer profile no longer exists.',
                ]);
            }

            $products = DB::table('products')
                ->whereIn('id', array_keys($quantities))
                ->where('is_active', true)
                ->where('is_available', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'name', 'base_price'])
                ->keyBy('id');
            if ($products->count() !== count($quantities)) {
                throw ValidationException::withMessages([
                    'items' => 'One or more selected products are unavailable.',
                ]);
            }

            $productIds = array_keys($quantities);
            $recipes = DB::table('product_ingredients')
                ->whereIn('product_id', $productIds)
                ->orderBy('product_id')
                ->orderBy('ingredient_id')
                ->lockForUpdate()
                ->get(['product_id', 'ingredient_id', 'quantity_per_unit']);

            $requiredIngredients = [];
            foreach ($recipes as $recipe) {
                $perUnitMicros = $this->quantityToMicros((string) $recipe->quantity_per_unit);
                $quantity = $quantities[(int) $recipe->product_id];
                if ($perUnitMicros > 0
                    && $quantity > intdiv(999_999_999_999, $perUnitMicros)) {
                    throw ValidationException::withMessages([
                        'items' => 'The requested quantity exceeds the inventory precision limit.',
                    ]);
                }
                $recipeMicros = $perUnitMicros * $quantity;
                $alreadyRequired = $requiredIngredients[(int) $recipe->ingredient_id] ?? 0;
                if ($recipeMicros > 999_999_999_999 - $alreadyRequired) {
                    throw ValidationException::withMessages([
                        'items' => 'The requested quantity exceeds the inventory precision limit.',
                    ]);
                }
                $requiredIngredients[(int) $recipe->ingredient_id] = $alreadyRequired + $recipeMicros;
            }
            ksort($requiredIngredients, SORT_NUMERIC);

            $subtotalCents = 0;
            $lockedItems = [];
            foreach ($quantities as $productId => $quantity) {
                $product = $products->get($productId);
                $unitPriceCents = $this->moneyToCents((string) $product->base_price);
                if ($unitPriceCents > intdiv(999_999_999_999 - $subtotalCents, $quantity)) {
                    throw ValidationException::withMessages([
                        'items' => 'The POS order total exceeds the supported financial range.',
                    ]);
                }
                $lineTotalCents = $unitPriceCents * $quantity;
                $subtotalCents += $lineTotalCents;
                $lockedItems[] = [
                    'product_id' => (int) $productId,
                    'name' => $product->name,
                    'quantity' => $quantity,
                    'unit_price_cents' => $unitPriceCents,
                    'line_total_cents' => $lineTotalCents,
                ];
            }

            $cashReceivedCents = $paymentMethod === 'cash'
                ? $this->moneyToCents((string) ($cashReceived ?? $this->centsToMoney($subtotalCents)))
                : null;
            if ($cashReceivedCents !== null && $cashReceivedCents < $subtotalCents) {
                throw ValidationException::withMessages([
                    'cash_received' => 'Cash received must be at least the order total.',
                ]);
            }

            $gcashDeadlineAt = null;
            if ($paymentMethod === 'gcash') {
                $settings = DB::table('app_settings')
                    ->whereIn('key', [
                        'gcash_payment_deadline_minutes',
                        'gcash_display_name',
                        'gcash_mobile_number',
                    ])
                    ->orderBy('key')
                    ->lockForUpdate()
                    ->pluck('value', 'key');
                if (! is_numeric($settings['gcash_payment_deadline_minutes'] ?? null)
                    || (int) $settings['gcash_payment_deadline_minutes'] < 1
                    || trim((string) ($settings['gcash_display_name'] ?? '')) === ''
                    || trim((string) ($settings['gcash_mobile_number'] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        'payment_method' => 'Manual GCash is unavailable until a Manager configures the payment instructions and deadline.',
                    ]);
                }
                $gcashDeadlineAt = now()->addMinutes((int) $settings['gcash_payment_deadline_minutes']);
            }

            $balances = DB::table('inventory_balances')
                ->where('inventory_account_id', $candidate['inventory_account_id'])
                ->whereIn('ingredient_id', array_keys($requiredIngredients))
                ->orderBy('ingredient_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('ingredient_id');
            foreach ($requiredIngredients as $ingredientId => $requiredMicros) {
                $balance = $balances->get($ingredientId);
                $availableMicros = $balance
                    ? $this->quantityToMicros((string) $balance->on_hand_quantity)
                        - $this->quantityToMicros((string) $balance->reserved_quantity)
                    : 0;
                if (! $balance || $availableMicros < $requiredMicros) {
                    throw ValidationException::withMessages([
                        'inventory' => 'Sufficient inventory is not available at this POS location.',
                    ]);
                }
            }

            $status = $paymentMethod === 'cash' ? 'confirmed' : 'pending_payment';
            $paymentStatus = $paymentMethod === 'cash' ? 'paid' : 'pending_verification';
            $orderNumber = 'MJPOS'.now()->format('YmdHis').'-'
                .str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
            $orderId = DB::table('orders')->insertGetId([
                'order_number' => $orderNumber,
                'order_channel' => 'pos',
                'customer_profile_id' => $customerProfileId,
                'assigned_location_id' => $candidate['location_id'],
                'assigned_mobile_cart_id' => $candidate['mobile_cart_id'],
                'customer_address_id' => null,
                'status' => $status,
                'payment_status' => $paymentStatus,
                'subtotal_snapshot' => $this->centsToMoney($subtotalCents),
                'product_discount_snapshot' => '0.00',
                'delivery_fee_snapshot' => '0.00',
                'free_delivery_discount_snapshot' => '0.00',
                'final_total_snapshot' => $this->centsToMoney($subtotalCents),
                'gcash_deadline_at' => $gcashDeadlineAt,
                'submitted_at' => now(),
                'completed_at' => null,
                'cancelled_at' => null,
                'expired_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($lockedItems as $item) {
                DB::table('order_items')->insert([
                    'order_id' => $orderId,
                    'product_id' => $item['product_id'],
                    'product_name_snapshot' => $item['name'],
                    'unit_price_snapshot' => $this->centsToMoney($item['unit_price_cents']),
                    'quantity' => $item['quantity'],
                    'line_total_snapshot' => $this->centsToMoney($item['line_total_cents']),
                    'created_at' => now(),
                ]);
            }

            DB::table('order_status_history')->insert([
                'order_id' => $orderId,
                'from_status' => null,
                'to_status' => $status,
                'actor_user_id' => $employee->user_id,
                'actor_employee_id' => $employee->id,
                'reason' => 'POS order submitted',
                'occurred_at' => now(),
            ]);

            DB::table('order_assignment_history')->insert([
                'order_id' => $orderId,
                'previous_location_id' => null,
                'previous_mobile_cart_id' => null,
                'new_location_id' => $candidate['location_id'],
                'new_mobile_cart_id' => $candidate['mobile_cart_id'],
                'inventory_account_id' => $candidate['inventory_account_id'],
                'manager_employee_id' => null,
                'assigned_by_employee_id' => $employee->id,
                'assignment_method' => 'pos',
                'provider' => null,
                'routing_profile' => null,
                'returned_road_distance_meters' => null,
                'reason' => 'Cashier POS location assignment',
                'occurred_at' => now(),
            ]);

            $paymentId = DB::table('payments')->insertGetId([
                'order_id' => $orderId,
                'method' => $paymentMethod,
                'status' => $paymentStatus,
                'original_amount' => $this->centsToMoney($subtotalCents),
                'cash_received' => $cashReceivedCents === null ? null : $this->centsToMoney($cashReceivedCents),
                'change_amount' => $cashReceivedCents === null
                    ? null
                    : $this->centsToMoney($cashReceivedCents - $subtotalCents),
                'remaining_refundable_amount' => $paymentMethod === 'cash'
                    ? $this->centsToMoney($subtotalCents)
                    : '0.00',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($paymentMethod === 'cash') {
                DB::table('payment_attempts')->insert([
                    'payment_id' => $paymentId,
                    'order_id' => $orderId,
                    'method' => 'cash',
                    'status' => 'paid',
                    'submitted_amount' => $this->centsToMoney($subtotalCents),
                    'gcash_reference' => null,
                    'evidence_metadata' => null,
                    'submitted_by_customer_profile_id' => $customerProfileId,
                    'submitted_by_employee_id' => $employee->id,
                    'submitted_at' => now(),
                    'reviewed_by_employee_id' => $employee->id,
                    'reviewed_location_id' => $candidate['location_id'],
                    'reviewed_at' => now(),
                    'rejection_reason' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach ($requiredIngredients as $ingredientId => $requiredMicros) {
                $balance = $balances->get($ingredientId);
                $reservedBefore = $this->quantityToMicros((string) $balance->reserved_quantity);
                $reservedAfter = $reservedBefore + $requiredMicros;
                DB::table('inventory_balances')
                    ->where('id', $balance->id)
                    ->update([
                        'reserved_quantity' => $this->microsToQuantity($reservedAfter),
                        'updated_at' => now(),
                    ]);
                DB::table('inventory_transactions')->insert([
                    'inventory_account_id' => $candidate['inventory_account_id'],
                    'ingredient_id' => $ingredientId,
                    'order_reference' => $orderNumber,
                    'transaction_type' => 'reservation',
                    'quantity_change' => $this->microsToQuantity($requiredMicros),
                    'on_hand_before' => (string) $balance->on_hand_quantity,
                    'on_hand_after' => (string) $balance->on_hand_quantity,
                    'reserved_before' => $this->microsToQuantity($reservedBefore),
                    'reserved_after' => $this->microsToQuantity($reservedAfter),
                    'actor_type' => 'employee',
                    'actor_id' => $employee->id,
                    'occurred_at' => now(),
                    'reason' => 'POS order inventory reservation',
                ]);
                DB::table('inventory_reservations')->insert([
                    'order_reference' => $orderNumber,
                    'order_id' => $orderId,
                    'location_id' => $candidate['location_id'],
                    'mobile_cart_id' => $candidate['mobile_cart_id'],
                    'ingredient_id' => $ingredientId,
                    'reserved_quantity' => $this->microsToQuantity($requiredMicros),
                    'status' => 'active',
                    'reserved_at' => now(),
                    'committed_at' => null,
                    'released_at' => null,
                    'release_reason' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($customerProfileId !== null) {
                $this->notifications->notifyCustomer(
                    (int) $orderId,
                    'pos_order_submitted',
                    'POS order submitted',
                    'A POS order associated with your account was created.',
                );
            }

            return [
                'id' => (int) $orderId,
                'order_number' => $orderNumber,
                'order_channel' => 'pos',
                'status' => $status,
                'payment_status' => $paymentStatus,
                'payment_method' => $paymentMethod,
                'subtotal' => $this->centsToMoney($subtotalCents),
                'total' => $this->centsToMoney($subtotalCents),
                'gcash_deadline_at' => $gcashDeadlineAt?->toISOString(),
                'assigned_location_id' => (int) $candidate['location_id'],
                'assigned_mobile_cart_id' => $candidate['mobile_cart_id'],
            ];
        });
    }

    public function orders(Employee $employee, string $channel = 'pos', bool $activeOnly = false): LengthAwarePaginator
    {
        $this->assertPosEmployee($employee);
        $query = Order::query()
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->when($activeOnly, fn ($query) => $query->where('status', '<>', 'completed'))
            ->when($channel !== 'all', fn ($query) => $query->where('order_channel', $channel))
            ->with([
                'items',
                'payment.attempts:id,payment_id,order_id,method,status,submitted_amount,gcash_reference,submitted_at,submitted_by_employee_id,reviewed_by_employee_id,reviewed_at,rejection_reason',
                'customerProfile:id,full_name,mobile_number',
                'statusHistory',
                'assignedLocation:id,name,location_code',
                'assignedMobileCart:id,asset_code',
                'customerAddress.barangay:id,name',
                'posCashReturns:id,order_id,payment_id,amount,reason,returned_by_employee_id,returned_at',
                'posCashReturns.returnedBy:id,full_name',
            ])
            ->orderByDesc('submitted_at');

        if (! $employee->hasRole('manager')) {
            $locationIds = $employee->activeLocationAssignments()->pluck('location_id');
            $today = Carbon::now('Asia/Manila')->startOfDay();
            $query
                ->whereIn('assigned_location_id', $locationIds)
                ->where('submitted_at', '>=', $today->copy()->setTimezone('UTC'))
                ->where('submitted_at', '<', $today->copy()->addDay()->setTimezone('UTC'));
        }

        return $query->paginate(30);
    }

    private function lockLocationContext(array $candidate): void
    {
        $locationId = (int) $candidate['location_id'];
        $mobileCartId = $candidate['mobile_cart_id'] === null
            ? null
            : (int) $candidate['mobile_cart_id'];
        $deploymentId = $candidate['deployment_id'] === null
            ? null
            : (int) $candidate['deployment_id'];
        $records = $this->deploymentLocks->acquire(new CartDeploymentLockPlan(
            locationIds: [$locationId],
            mobileCartIds: $mobileCartId === null ? [] : [$mobileCartId],
            cartDeploymentIds: $deploymentId === null ? [] : [$deploymentId],
            expectedDeploymentParents: $deploymentId === null
                ? []
                : [
                    $deploymentId => [
                        'location_id' => $locationId,
                        'mobile_cart_id' => $mobileCartId,
                    ],
                ],
        ));

        $location = $records->locations[$locationId];
        if ($location->status !== 'active') {
            throw ValidationException::withMessages([
                'inventory_account_id' => 'The POS location is no longer active.',
            ]);
        }
        if ($mobileCartId !== null) {
            $mobileCart = $records->mobileCarts[$mobileCartId];
            $deployment = $records->cartDeployments[$deploymentId];
            if ($mobileCart->status !== 'in_service'
                || $deployment->status !== 'active'
                || $deployment->started_at > now()
                || $deployment->scheduled_end_at < now()) {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'The mobile cart no longer has an eligible active deployment.',
                ]);
            }
        }
    }

    private function assertPosEmployee(Employee $employee): void
    {
        if ($employee->terminated_at !== null
            || (! $employee->hasRole('cashier') && ! $employee->hasRole('manager'))) {
            abort(403, 'An active Cashier or Manager account is required for POS.');
        }
    }

    private function moneyToCents(string $amount): int
    {
        $amount = trim($amount);
        if (! preg_match('/^\d+(?:\.\d{1,6})?$/', $amount)) {
            throw new RuntimeException('Invalid monetary value.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $fraction = str_pad($fraction, 4, '0');

        return ((int) $whole * 100)
            + (int) substr($fraction, 0, 2)
            + (strlen($fraction) > 2 && (int) $fraction[2] >= 5 ? 1 : 0);
    }

    private function quantityToMicros(string $quantity): int
    {
        [$whole, $fraction] = array_pad(explode('.', $quantity, 2), 2, '');

        return ((int) $whole * 1_000_000)
            + (int) str_pad(substr($fraction, 0, 6), 6, '0');
    }

    private function microsToQuantity(int $micros): string
    {
        return intdiv($micros, 1_000_000).'.'.str_pad(
            (string) ($micros % 1_000_000),
            6,
            '0',
            STR_PAD_LEFT,
        );
    }

    private function centsToMoney(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
