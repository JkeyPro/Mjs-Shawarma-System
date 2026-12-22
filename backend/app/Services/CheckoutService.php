<?php

namespace App\Services;

use App\Models\CustomerAddress;
use App\Models\Employee;
use App\Models\User;
use App\Services\Routing\RoutingProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CheckoutService
{
    public function __construct(
        private readonly RoutingProvider $routing,
        private readonly NotificationService $notifications,
        private readonly CustomerOriginResolver $customerOrigins,
    ) {}

    public function quote(User $user, int $addressId): array
    {
        $profile = $user->customerProfile;
        abort_unless($profile, 403, 'Customer profile is required.');

        $address = CustomerAddress::query()
            ->whereKey($addressId)
            ->where('customer_profile_id', $profile->id)
            ->with('barangay')
            ->first();
        if (! $address) {
            throw ValidationException::withMessages([
                'address_id' => 'A valid delivery address is required.',
            ]);
        }

        $zones = DB::table('delivery_zone_barangays')
            ->join('delivery_zones', 'delivery_zones.id', '=', 'delivery_zone_barangays.delivery_zone_id')
            ->where('delivery_zone_barangays.barangay_id', $address->barangay_id)
            ->where('delivery_zones.is_active', true)
            ->select('delivery_zones.fixed_delivery_fee')
            ->get();
        if ($zones->count() !== 1) {
            throw ValidationException::withMessages([
                'address_id' => 'The selected address does not have unambiguous active delivery coverage.',
            ]);
        }
        $deliveryFeeCents = $this->moneyToCents((string) $zones->first()->fixed_delivery_fee);

        $cart = $profile->cart()->with('items.product.ingredients')->first();
        if (! $cart || $cart->items->isEmpty()) {
            throw ValidationException::withMessages([
                'cart' => 'A non-empty persistent cart is required.',
            ]);
        }

        $subtotalCents = 0;
        $requiredIngredients = [];
        $quoteItems = [];
        foreach ($cart->items as $item) {
            $product = $item->product;
            if (! $product || ! $product->is_active || ! $product->is_available) {
                throw ValidationException::withMessages([
                    'cart' => 'The cart contains an unavailable product.',
                ]);
            }

            $unitPriceCents = $this->moneyToCents((string) $product->base_price);
            $subtotalCents += $unitPriceCents * (int) $item->quantity;
            $quoteItems[] = [
                'product_id' => (int) $item->product_id,
                'quantity' => (int) $item->quantity,
                'unit_price_cents' => $unitPriceCents,
            ];
            foreach ($product->ingredients as $ingredient) {
                $requiredIngredients[$ingredient->id] =
                    ($requiredIngredients[$ingredient->id] ?? 0.0)
                    + ((float) $ingredient->pivot->quantity_per_unit * (int) $item->quantity);
            }
        }

        $minimumEnabled = DB::table('app_settings')
            ->where('key', 'minimum_order_enabled')
            ->value('value') === 'true';
        $minimumCents = $minimumEnabled
            ? $this->moneyToCents((string) (
                DB::table('app_settings')->where('key', 'minimum_order_amount')->value('value') ?? '0'
            ))
            : 0;
        $eligibleLocations = $this->eligibleCandidates($requiredIngredients);
        $origin = $this->customerOrigins->resolve($address);
        $rankedLocations = $this->rankCandidates($eligibleLocations, $origin);

        return [
            'items' => array_map(fn ($item): array => [
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'unit_price' => $this->centsToMoney($item['unit_price_cents']),
            ], $quoteItems),
            'food_subtotal' => $this->centsToMoney($subtotalCents),
            'delivery_fee' => $this->centsToMoney($deliveryFeeCents),
            'final_total' => $this->centsToMoney($subtotalCents + $deliveryFeeCents),
            'minimum_order_enabled' => $minimumEnabled,
            'minimum_order_amount' => $this->centsToMoney($minimumCents),
            'minimum_order_met' => $subtotalCents >= $minimumCents,
            'eligible_location_count' => count($rankedLocations),
            'eligible_locations' => $rankedLocations,
            'distance_basis' => $origin['basis'] ?? null,
            'distance_is_approximate' => $origin['is_approximate'] ?? false,
            'can_submit' => $subtotalCents >= $minimumCents && $rankedLocations !== [],
        ];
    }

    public function checkout(
        User $user,
        int $addressId,
        string $method,
        ?int $customerSelectedLocationId = null,
        ?int $managerOverrideLocationId = null,
        ?int $managerOverrideEmployeeId = null,
        ?int $customerSelectedInventoryAccountId = null,
    ): array {
        if (! in_array($method, ['cod', 'gcash'], true)) {
            throw ValidationException::withMessages([
                'payment_method' => 'Payment method must be COD or GCash.',
            ]);
        }

        if ($method === 'gcash') {
            $gcashSettings = DB::table('app_settings')
                ->whereIn('key', ['gcash_display_name', 'gcash_mobile_number'])
                ->pluck('value', 'key');
            if (trim((string) ($gcashSettings['gcash_display_name'] ?? '')) === ''
                || trim((string) ($gcashSettings['gcash_mobile_number'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'payment_method' => 'Manual GCash is unavailable until payment instructions are configured.',
                ]);
            }
        }

        $profile = $user->customerProfile;
        abort_unless($profile, 403, 'Customer profile is required.');

        $address = CustomerAddress::query()
            ->whereKey($addressId)
            ->where('customer_profile_id', $profile->id)
            ->with('barangay')
            ->first();

        if (! $address) {
            throw ValidationException::withMessages([
                'address_id' => 'A valid delivery address is required.',
            ]);
        }

        $zone = DB::table('delivery_zone_barangays')
            ->join('delivery_zones', 'delivery_zones.id', '=', 'delivery_zone_barangays.delivery_zone_id')
            ->where('delivery_zone_barangays.barangay_id', $address->barangay_id)
            ->where('delivery_zones.is_active', true)
            ->select([
                'delivery_zones.id',
                'delivery_zones.fixed_delivery_fee',
            ])
            ->get();

        if ($zone->isEmpty()) {
            throw ValidationException::withMessages([
                'address_id' => 'The selected address is outside active delivery coverage.',
            ]);
        }
        if ($zone->count() !== 1) {
            throw ValidationException::withMessages([
                'address_id' => 'The selected barangay has ambiguous active delivery coverage.',
            ]);
        }

        $deliveryFeeCents = $this->moneyToCents((string) $zone->first()->fixed_delivery_fee);

        $cart = $profile->cart()->with(['items.product.ingredients'])->first();
        if (! $cart || $cart->items->isEmpty()) {
            throw ValidationException::withMessages([
                'cart' => 'A non-empty persistent cart is required.',
            ]);
        }

        $foodSubtotalCents = 0;
        $requiredIngredients = [];
        foreach ($cart->items as $item) {
            $product = $item->product;
            if (! $product || ! $product->is_active || ! $product->is_available) {
                throw ValidationException::withMessages([
                    'cart' => 'The cart contains an unavailable product.',
                ]);
            }

            $unitPriceCents = $this->moneyToCents((string) $product->base_price);
            $foodSubtotalCents += $unitPriceCents * $item->quantity;

            foreach ($product->ingredients as $ingredient) {
                $quantityPerUnit = (string) $ingredient->pivot->quantity_per_unit;
                $requiredIngredients[$ingredient->id] =
                    ($requiredIngredients[$ingredient->id] ?? '0') + $quantityPerUnit * $item->quantity;
            }
        }

        $minimumEnabled = DB::table('app_settings')
            ->where('key', 'minimum_order_enabled')
            ->value('value') === 'true';
        if ($minimumEnabled) {
            $minimumValue = DB::table('app_settings')
                ->where('key', 'minimum_order_amount')
                ->value('value');
            $minimumCents = $this->moneyToCents((string) ($minimumValue ?? '0'));
            if ($foodSubtotalCents < $minimumCents) {
                throw ValidationException::withMessages([
                    'cart' => 'The food subtotal does not meet the minimum order amount.',
                ]);
            }
        }

        $candidateRows = $this->eligibleCandidates($requiredIngredients);
        if ($candidateRows === []) {
            throw ValidationException::withMessages([
                'location' => 'No eligible location has sufficient inventory.',
            ]);
        }

        $selected = null;
        $routingProvider = 'Just Routing';
        $routingProfile = 'motorcycle';
        $routingDistance = null;
        $assignmentMethod = 'automatic';
        $origin = null;

        if ($managerOverrideLocationId !== null) {
            $manager = $managerOverrideEmployeeId !== null
                ? Employee::query()->find($managerOverrideEmployeeId)
                : null;
            if (! $manager
                || ! $manager->hasRole('manager')
                || ! $manager->isAssignedToLocation($managerOverrideLocationId)
                    && ! $this->managerHasCrossLocationAccess($manager)) {
                throw ValidationException::withMessages([
                    'location' => 'The Manager override is not authorized.',
                ]);
            }

            $selected = collect($candidateRows)->first(
                fn (object $row): bool => (int) $row->location_id === $managerOverrideLocationId
            );
            if (! $selected) {
                throw ValidationException::withMessages([
                    'location' => 'The selected location is not eligible.',
                ]);
            }
            $assignmentMethod = 'manager_override';
        } else {
            $origin = $this->customerOrigins->resolve($address);
            $routingResults = $this->rankCandidates($candidateRows, $origin);
            if ($routingResults === []) {
                throw ValidationException::withMessages([
                    'location' => 'No valid motorcycle route is available.',
                ]);
            }

            $winner = $customerSelectedInventoryAccountId !== null
                ? collect($routingResults)->first(
                    fn (array $option): bool => (int) $option['inventory_account_id'] === $customerSelectedInventoryAccountId
                )
                : ($customerSelectedLocationId === null
                    ? $routingResults[0]
                    : collect($routingResults)->first(
                        fn (array $option): bool => (int) $option['location_id'] === $customerSelectedLocationId
                    ));
            if (! $winner) {
                throw ValidationException::withMessages([
                    'location' => 'The selected fulfillment option is no longer eligible.',
                ]);
            }

            $routingDistance = $winner['distance_meters'];
            $selected = collect($candidateRows)->first(
                fn (object $row): bool => (int) $row->inventory_account_id === (int) $winner['inventory_account_id']
            );
            if ($customerSelectedInventoryAccountId !== null || $customerSelectedLocationId !== null) {
                $assignmentMethod = 'customer_choice';
            }
            if ($origin['is_approximate'] ?? false) {
                $routingProvider .= ' · barangay approximate';
            }
        }

        if (! $selected) {
            throw ValidationException::withMessages([
                'location' => 'No eligible location could be selected.',
            ]);
        }

        return DB::transaction(function () use (
            $user,
            $profile,
            $cart,
            $address,
            $method,
            $selected,
            $customerSelectedInventoryAccountId,
            $foodSubtotalCents,
            $routingProvider,
            $routingProfile,
            $routingDistance,
            $assignmentMethod,
            $managerOverrideEmployeeId,
        ): array {
            $lockedCart = DB::table('carts')
                ->where('id', $cart->id)
                ->where('customer_profile_id', $profile->id)
                ->lockForUpdate()
                ->first();
            if (! $lockedCart) {
                throw ValidationException::withMessages([
                    'cart' => 'The cart is no longer owned by this customer.',
                ]);
            }

            $lockedAddress = DB::table('customer_addresses')
                ->where('id', $address->id)
                ->where('customer_profile_id', $profile->id)
                ->lockForUpdate()
                ->first();
            if (! $lockedAddress) {
                throw ValidationException::withMessages([
                    'address_id' => 'The delivery address is invalid.',
                ]);
            }
            $addressArea = DB::table('barangays')
                ->where('id', $lockedAddress->barangay_id)
                ->first(['name', 'city']);
            if (! $addressArea) {
                throw ValidationException::withMessages([
                    'address_id' => 'The delivery address barangay is no longer available.',
                ]);
            }

            $activeZoneCount = DB::table('delivery_zone_barangays')
                ->join('delivery_zones', 'delivery_zones.id', '=', 'delivery_zone_barangays.delivery_zone_id')
                ->where('delivery_zone_barangays.barangay_id', $lockedAddress->barangay_id)
                ->where('delivery_zones.is_active', true)
                ->select([
                    'delivery_zones.id',
                    'delivery_zones.fixed_delivery_fee',
                ])
                ->lockForUpdate()
                ->get();
            if ($activeZoneCount->count() !== 1) {
                throw ValidationException::withMessages([
                    'address_id' => 'The delivery address coverage is ambiguous or inactive.',
                ]);
            }
            $lockedDeliveryFeeCents = $this->moneyToCents(
                (string) $activeZoneCount->first()->fixed_delivery_fee
            );

            $location = DB::table('locations')
                ->where('id', $selected->location_id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            if (! $location) {
                throw ValidationException::withMessages([
                    'location' => 'The selected location is no longer active.',
                ]);
            }

            if ($selected->mobile_cart_id !== null) {
                $mobileCart = DB::table('mobile_carts')
                    ->where('id', $selected->mobile_cart_id)
                    ->where('status', 'in_service')
                    ->lockForUpdate()
                    ->first();
                if (! $mobileCart) {
                    throw ValidationException::withMessages([
                        'location' => 'The selected mobile cart is no longer eligible.',
                    ]);
                }

                $activeDeployment = DB::table('cart_deployments')
                    ->where('mobile_cart_id', $selected->mobile_cart_id)
                    ->where('location_id', $selected->location_id)
                    ->where('status', 'active')
                    ->where('started_at', '<=', now())
                    ->where('scheduled_end_at', '>=', now())
                    ->lockForUpdate()
                    ->first();
                if (! $activeDeployment) {
                    throw ValidationException::withMessages([
                        'location' => 'The selected mobile cart has no eligible active deployment.',
                    ]);
                }
            }

            $lockedInventoryAccount = DB::table('inventory_accounts')
                ->where('id', $selected->inventory_account_id)
                ->lockForUpdate()
                ->first();
            $accountMatchesSelection = $lockedInventoryAccount
                && (bool) $lockedInventoryAccount->is_active
                && ($selected->mobile_cart_id === null
                    ? (int) $lockedInventoryAccount->location_id === (int) $selected->location_id
                        && $lockedInventoryAccount->mobile_cart_id === null
                    : $lockedInventoryAccount->location_id === null
                        && (int) $lockedInventoryAccount->mobile_cart_id === (int) $selected->mobile_cart_id);
            if ($customerSelectedInventoryAccountId !== null
                && (int) $selected->inventory_account_id !== $customerSelectedInventoryAccountId) {
                $accountMatchesSelection = false;
            }
            if (! $accountMatchesSelection) {
                throw ValidationException::withMessages([
                    'location' => 'The selected inventory account is no longer eligible.',
                ]);
            }

            $lockedItems = DB::table('cart_items')
                ->join('products', 'products.id', '=', 'cart_items.product_id')
                ->where('cart_items.cart_id', $cart->id)
                ->where('products.is_active', true)
                ->where('products.is_available', true)
                ->select([
                    'cart_items.product_id',
                    'cart_items.quantity',
                    'products.name',
                    'products.base_price',
                ])
                ->orderBy('cart_items.product_id')
                ->lockForUpdate()
                ->get();
            if ($lockedItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'cart' => 'The cart is empty or contains unavailable products.',
                ]);
            }

            $recalculatedSubtotal = 0;
            $recalculatedIngredients = [];
            foreach ($lockedItems as $item) {
                $unitPriceCents = $this->moneyToCents((string) $item->base_price);
                $recalculatedSubtotal += $unitPriceCents * (int) $item->quantity;

                $recipeRows = DB::table('product_ingredients')
                    ->where('product_id', $item->product_id)
                    ->get();
                foreach ($recipeRows as $recipe) {
                    $recalculatedIngredients[$recipe->ingredient_id] =
                        ($recalculatedIngredients[$recipe->ingredient_id] ?? 0.0)
                        + ((float) $recipe->quantity_per_unit * (int) $item->quantity);
                }
            }

            if ($recalculatedSubtotal !== $foodSubtotalCents) {
                throw ValidationException::withMessages([
                    'cart' => 'Product prices changed before checkout completed.',
                ]);
            }

            $minimumEnabled = DB::table('app_settings')
                ->where('key', 'minimum_order_enabled')
                ->lockForUpdate()
                ->value('value') === 'true';
            if ($minimumEnabled) {
                $minimumValue = DB::table('app_settings')
                    ->where('key', 'minimum_order_amount')
                    ->lockForUpdate()
                    ->value('value');
                $minimumCents = $this->moneyToCents((string) ($minimumValue ?? '0'));
                if ($recalculatedSubtotal < $minimumCents) {
                    throw ValidationException::withMessages([
                        'cart' => 'The food subtotal does not meet the minimum order amount.',
                    ]);
                }
            }

            $gcashDeadlineAt = null;
            if ($method === 'gcash') {
                $deadlineSetting = DB::table('app_settings')
                    ->where('key', 'gcash_payment_deadline_minutes')
                    ->lockForUpdate()
                    ->first();
                if (! $deadlineSetting
                    || ! is_numeric($deadlineSetting->value)
                    || (int) $deadlineSetting->value < 1) {
                    throw ValidationException::withMessages([
                        'payment_method' => 'Manual GCash checkout is unavailable until a Manager configures the payment deadline.',
                    ]);
                }
                $gcashDeadlineAt = now()->addMinutes((int) $deadlineSetting->value);
            }

            $lockedBalances = DB::table('inventory_balances')
                ->where('inventory_account_id', $selected->inventory_account_id)
                ->whereIn('ingredient_id', array_keys($recalculatedIngredients))
                ->orderBy('ingredient_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('ingredient_id');

            foreach ($recalculatedIngredients as $ingredientId => $required) {
                $balance = $lockedBalances->get((int) $ingredientId);
                $available = $balance
                    ? (float) $balance->on_hand_quantity - (float) $balance->reserved_quantity
                    : 0.0;
                if (! $balance || $available < $required) {
                    throw ValidationException::withMessages([
                        'inventory' => 'Sufficient inventory is not available.',
                    ]);
                }
            }

            foreach ($recalculatedIngredients as $ingredientId => $required) {
                $balance = $lockedBalances->get((int) $ingredientId);
                $reservedBefore = (float) $balance->reserved_quantity;
                $reservedAfter = $reservedBefore + $required;
                DB::table('inventory_balances')
                    ->where('id', $balance->id)
                    ->update([
                        'reserved_quantity' => $reservedAfter,
                        'updated_at' => now(),
                    ]);

                DB::table('inventory_transactions')->insert([
                    'inventory_account_id' => $selected->inventory_account_id,
                    'ingredient_id' => $ingredientId,
                    'order_reference' => null,
                    'transaction_type' => 'reservation',
                    'quantity_change' => $required,
                    'on_hand_before' => (string) $balance->on_hand_quantity,
                    'on_hand_after' => (string) $balance->on_hand_quantity,
                    'reserved_before' => (string) $balance->reserved_quantity,
                    'reserved_after' => number_format($reservedAfter, 6, '.', ''),
                    'actor_type' => 'customer',
                    'actor_id' => $profile->id,
                    'occurred_at' => now(),
                    'reason' => 'Checkout inventory reservation',
                ]);
            }

            $finalTotalCents = $recalculatedSubtotal + $lockedDeliveryFeeCents;

            $orderNumber = 'MJ'.now()->format('YmdHis').'-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);

            $orderId = DB::table('orders')->insertGetId([
                'order_number' => $orderNumber,
                'order_channel' => 'online',
                'customer_profile_id' => $profile->id,
                'assigned_location_id' => $selected->location_id,
                'assigned_mobile_cart_id' => $selected->mobile_cart_id,
                'customer_address_id' => $address->id,
                'status' => $method === 'cod' ? 'confirmed' : 'pending_payment',
                'payment_status' => $method === 'cod' ? 'unpaid' : 'pending_verification',
                'subtotal_snapshot' => $this->centsToMoney($recalculatedSubtotal),
                'product_discount_snapshot' => '0.00',
                'delivery_fee_snapshot' => $this->centsToMoney($lockedDeliveryFeeCents),
                'free_delivery_discount_snapshot' => '0.00',
                'final_total_snapshot' => $this->centsToMoney($finalTotalCents),
                'gcash_deadline_at' => $gcashDeadlineAt,
                'submitted_at' => now(),
                'completed_at' => null,
                'cancelled_at' => null,
                'expired_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('order_delivery_address_snapshots')->insert([
                'order_id' => $orderId,
                'recipient_name' => $profile->full_name,
                'contact_number' => $lockedAddress->recipient_mobile_number,
                'full_address' => $lockedAddress->full_address,
                'barangay_name' => $addressArea->name,
                'city' => $addressArea->city,
                'province' => 'Davao del Norte',
                'landmark' => $lockedAddress->landmark,
                'delivery_instructions' => $lockedAddress->delivery_instructions,
                'latitude' => $lockedAddress->latitude,
                'longitude' => $lockedAddress->longitude,
                'captured_at' => now(),
                'created_at' => now(),
            ]);

            foreach ($lockedItems as $item) {
                $unitPriceCents = $this->moneyToCents((string) $item->base_price);
                DB::table('order_items')->insert([
                    'order_id' => $orderId,
                    'product_id' => $item->product_id,
                    'product_name_snapshot' => $item->name,
                    'unit_price_snapshot' => $this->centsToMoney($unitPriceCents),
                    'quantity' => $item->quantity,
                    'line_total_snapshot' => $this->centsToMoney($unitPriceCents * (int) $item->quantity),
                    'created_at' => now(),
                ]);
            }

            DB::table('order_status_history')->insert([
                'order_id' => $orderId,
                'from_status' => null,
                'to_status' => $method === 'cod' ? 'confirmed' : 'pending_payment',
                'actor_user_id' => $user->id,
                'actor_employee_id' => null,
                'reason' => 'Order submitted',
                'occurred_at' => now(),
            ]);

            DB::table('order_assignment_history')->insert([
                'order_id' => $orderId,
                'previous_location_id' => null,
                'previous_mobile_cart_id' => null,
                'new_location_id' => $selected->location_id,
                'new_mobile_cart_id' => $selected->mobile_cart_id,
                'inventory_account_id' => $selected->inventory_account_id,
                'manager_employee_id' => $managerOverrideEmployeeId,
                'assignment_method' => $assignmentMethod,
                'provider' => $routingProvider,
                'routing_profile' => $routingProfile,
                'returned_road_distance_meters' => $routingDistance === null
                    ? null
                    : number_format($routingDistance, 3, '.', ''),
                'reason' => match ($assignmentMethod) {
                    'manager_override' => 'Manager routing fallback override',
                    'customer_choice' => 'Customer selected an eligible fulfillment option',
                    default => 'Automatic motorcycle road-distance assignment',
                },
                'occurred_at' => now(),
            ]);

            $paymentId = DB::table('payments')->insertGetId([
                'order_id' => $orderId,
                'method' => $method,
                'status' => $method === 'cod' ? 'unpaid' : 'pending_verification',
                'original_amount' => $this->centsToMoney($finalTotalCents),
                'remaining_refundable_amount' => $method === 'gcash'
                    ? '0.00'
                    : '0.00',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($recalculatedIngredients as $ingredientId => $required) {
                DB::table('inventory_reservations')->insert([
                    'order_reference' => (string) $orderNumber,
                    'order_id' => $orderId,
                    'location_id' => $selected->location_id,
                    'mobile_cart_id' => $selected->mobile_cart_id,
                    'ingredient_id' => $ingredientId,
                    'reserved_quantity' => number_format($required, 6, '.', ''),
                    'status' => 'active',
                    'reserved_at' => now(),
                    'committed_at' => null,
                    'released_at' => null,
                    'release_reason' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // The cart is the source of the order items, so consume it in the
            // same transaction as the order. This prevents a successful order
            // from leaving the customer's items available for a second checkout.
            DB::table('cart_items')
                ->where('cart_id', $cart->id)
                ->delete();

            $this->notifications->notifyCustomer(
                (int) $orderId,
                'order_submitted',
                'Order submitted',
                $method === 'gcash'
                    ? 'Your order was submitted and is waiting for GCash payment verification.'
                    : 'Your order was submitted and confirmed.',
            );
            $this->notifications->notifyStaffForOrder(
                (int) $orderId,
                'order_submitted',
                'New online order',
                'A new online order is ready for staff review.',
            );

            return [
                'order_id' => $orderId,
                'order_number' => $orderNumber,
                'status' => $method === 'cod' ? 'confirmed' : 'pending_payment',
                'payment_status' => $method === 'cod' ? 'unpaid' : 'pending_verification',
                'final_total' => $this->centsToMoney($finalTotalCents),
                'delivery_fee' => $this->centsToMoney($lockedDeliveryFeeCents),
                'assignment_method' => $assignmentMethod,
            ];
        });
    }

    private function eligibleCandidates(array $requiredIngredients): array
    {
        $rows = DB::table('inventory_accounts')
            ->leftJoin('locations', 'locations.id', '=', 'inventory_accounts.location_id')
            ->leftJoin('mobile_carts', 'mobile_carts.id', '=', 'inventory_accounts.mobile_cart_id')
            ->leftJoin('cart_deployments', function ($join): void {
                $join->on('cart_deployments.mobile_cart_id', '=', 'mobile_carts.id')
                    ->where('cart_deployments.status', 'active')
                    ->where('cart_deployments.started_at', '<=', now())
                    ->where('cart_deployments.scheduled_end_at', '>=', now());
            })
            ->leftJoin('locations as deployment_locations', 'deployment_locations.id', '=', 'cart_deployments.location_id')
            ->where('inventory_accounts.is_active', true)
            ->select([
                'inventory_accounts.id as inventory_account_id',
                'inventory_accounts.location_id as account_location_id',
                'inventory_accounts.mobile_cart_id',
                'locations.id as branch_location_id',
                'locations.status as location_status',
                'locations.latitude as branch_latitude',
                'locations.longitude as branch_longitude',
                'mobile_carts.status as mobile_cart_status',
                'mobile_carts.asset_code as mobile_cart_code',
                'mobile_carts.latitude as cart_latitude',
                'mobile_carts.longitude as cart_longitude',
                'cart_deployments.location_id as deployment_location_id',
                'deployment_locations.latitude as deployment_latitude',
                'deployment_locations.longitude as deployment_longitude',
            ])
            ->get();

        $candidates = [];
        foreach ($rows as $row) {
            $mobileCartId = $row->mobile_cart_id === null ? null : (int) $row->mobile_cart_id;
            $locationId = $mobileCartId === null
                ? (int) $row->account_location_id
                : (int) $row->deployment_location_id;

            if ($locationId === 0) {
                continue;
            }

            $location = DB::table('locations')->where('id', $locationId)->where('status', 'active')->first();
            if (! $location) {
                continue;
            }

            $latitude = $mobileCartId === null
                ? $row->branch_latitude
                : $row->deployment_latitude;
            $longitude = $mobileCartId === null
                ? $row->branch_longitude
                : $row->deployment_longitude;

            if ($latitude === null || $longitude === null) {
                continue;
            }

            if ($mobileCartId !== null) {
                if ($row->mobile_cart_status !== 'in_service') {
                    continue;
                }
                $deployment = DB::table('cart_deployments')
                    ->where('mobile_cart_id', $mobileCartId)
                    ->where('location_id', $locationId)
                    ->where('status', 'active')
                    ->where('started_at', '<=', now())
                    ->where('scheduled_end_at', '>=', now())
                    ->exists();
                if (! $deployment) {
                    continue;
                }
            }

            $eligible = true;
            foreach ($requiredIngredients as $ingredientId => $required) {
                $balance = DB::table('inventory_balances')
                    ->where('inventory_account_id', $row->inventory_account_id)
                    ->where('ingredient_id', $ingredientId)
                    ->first();
                $available = $balance
                    ? (float) $balance->on_hand_quantity - (float) $balance->reserved_quantity
                    : 0.0;
                if (! $balance || $available < $required) {
                    $eligible = false;
                    break;
                }
            }
            if (! $eligible) {
                continue;
            }

            $candidates[] = (object) [
                'inventory_account_id' => (int) $row->inventory_account_id,
                'location_id' => $locationId,
                'mobile_cart_id' => $mobileCartId,
                'location_name' => $location->name,
                'location_code' => $location->location_code,
                'mobile_cart_code' => $row->mobile_cart_code,
                'latitude' => (float) $latitude,
                'longitude' => (float) $longitude,
            ];
        }

        return $candidates;
    }

    /**
     * @param  array{latitude:float,longitude:float,basis:string,is_approximate:bool}|null  $origin
     */
    private function rankCandidates(array $candidates, ?array $origin): array
    {
        if ($candidates === []) {
            return [];
        }

        if ($origin === null) {
            throw ValidationException::withMessages([
                'address_id' => 'Select a map pin for this delivery address before selecting a delivery location. The barangay has no reliable representative coordinates.',
            ]);
        }

        $destinations = array_map(static fn (object $candidate): array => [
            'inventory_account_id' => (int) $candidate->inventory_account_id,
            'location_id' => (int) $candidate->location_id,
            'mobile_cart_id' => $candidate->mobile_cart_id,
            'longitude' => (float) $candidate->longitude,
            'latitude' => (float) $candidate->latitude,
        ], $candidates);

        try {
            $routingResults = $this->routing->motorcycleDistances(
                $origin['longitude'],
                $origin['latitude'],
                $destinations,
            );
        } catch (ConnectionException|RuntimeException) {
            throw ValidationException::withMessages([
                'location' => 'Routing is unavailable. Please try again shortly.',
            ]);
        }

        usort($routingResults, static function ($left, $right): int {
            $distanceComparison = $left->distanceMeters <=> $right->distanceMeters;

            return $distanceComparison !== 0
                ? $distanceComparison
                : $left->inventoryAccountId <=> $right->inventoryAccountId;
        });

        return array_values(array_map(function ($result) use ($candidates, $origin): array {
            $candidate = collect($candidates)->first(
                fn (object $row): bool => (int) $row->inventory_account_id === (int) $result->inventoryAccountId
            );
            if (! $candidate) {
                return [];
            }

            return [
                'inventory_account_id' => (int) $candidate->inventory_account_id,
                'location_id' => (int) $candidate->location_id,
                'location_name' => $candidate->location_name,
                'location_code' => $candidate->location_code,
                'mobile_cart_id' => $candidate->mobile_cart_id,
                'mobile_cart_code' => $candidate->mobile_cart_code,
                'is_mobile_cart' => $candidate->mobile_cart_id !== null,
                'distance_meters' => (float) $result->distanceMeters,
                'distance_label' => $this->distanceLabel((float) $result->distanceMeters),
                'distance_is_approximate' => $origin['is_approximate'],
                'distance_basis' => $origin['basis'],
            ];
        }, $routingResults));
    }

    private function distanceLabel(float $meters): string
    {
        return $meters >= 1000
            ? number_format($meters / 1000, 1).' km away'
            : number_format($meters, 0).' m away';
    }

    private function managerHasCrossLocationAccess(Employee $manager): bool
    {
        return $manager->hasRole('manager');
    }

    private function moneyToCents(string $amount): int
    {
        $amount = trim($amount);
        if (! preg_match('/^\d+(?:\.\d{1,6})?$/', $amount)) {
            throw new RuntimeException('Invalid monetary value.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $fraction = str_pad($fraction, 4, '0');
        $cents = ((int) $whole * 100)
            + (int) substr($fraction, 0, 2)
            + ($this->roundHalfUpDigit($fraction) ? 1 : 0);

        return $cents;
    }

    private function roundHalfUpDigit(string $fraction): bool
    {
        return strlen($fraction) > 2 && (int) $fraction[2] >= 5;
    }

    private function centsToMoney(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
