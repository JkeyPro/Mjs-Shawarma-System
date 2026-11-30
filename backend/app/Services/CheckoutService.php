<?php

namespace App\Services;

use App\Models\CustomerAddress;
use App\Models\Employee;
use App\Models\User;
use App\Services\Routing\RoutingProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CheckoutService
{
    public function __construct(
        private readonly RoutingProvider $routing,
        private readonly PromotionService $promotions,
        private readonly NotificationService $notifications,
    ) {}

    public function quote(User $user, int $addressId, array $promotionCodes = []): array
    {
        $profile = $user->customerProfile;
        abort_unless($profile, 403, 'Customer profile is required.');

        $address = CustomerAddress::query()
            ->whereKey($addressId)
            ->where('customer_profile_id', $profile->id)
            ->first();
        if (! $address
            || $address->latitude === null
            || $address->longitude === null
            || $address->map_pin_confirmed_at === null) {
            throw ValidationException::withMessages([
                'address_id' => 'A confirmed geocoded delivery address is required.',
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
        $promotionItems = [];
        foreach ($cart->items as $item) {
            $product = $item->product;
            if (! $product || ! $product->is_active || ! $product->is_available) {
                throw ValidationException::withMessages([
                    'cart' => 'The cart contains an unavailable product.',
                ]);
            }

            $unitPriceCents = $this->moneyToCents((string) $product->base_price);
            $subtotalCents += $unitPriceCents * (int) $item->quantity;
            $promotionItems[] = [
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

        $discounts = $this->promotions->calculate(
            (int) $profile->id,
            $promotionItems,
            $promotionCodes,
            $deliveryFeeCents,
        );
        $minimumEnabled = DB::table('app_settings')
            ->where('key', 'minimum_order_enabled')
            ->value('value') === 'true';
        $minimumCents = $minimumEnabled
            ? $this->moneyToCents((string) (
                DB::table('app_settings')->where('key', 'minimum_order_amount')->value('value') ?? '0'
            ))
            : 0;
        $eligibleSubtotalCents = $subtotalCents - $discounts['product_discount_cents'];
        $eligibleLocations = $this->eligibleCandidates($requiredIngredients);
        $freeDeliveryDiscountCents = min($deliveryFeeCents, $discounts['free_delivery_discount_cents']);

        return [
            'items' => array_map(fn ($item): array => [
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'unit_price' => $this->centsToMoney($item['unit_price_cents']),
            ], $promotionItems),
            'food_subtotal' => $this->centsToMoney($subtotalCents),
            'product_discount' => $this->centsToMoney($discounts['product_discount_cents']),
            'eligible_food_subtotal' => $this->centsToMoney($eligibleSubtotalCents),
            'delivery_fee' => $this->centsToMoney($deliveryFeeCents),
            'free_delivery_discount' => $this->centsToMoney($freeDeliveryDiscountCents),
            'final_total' => $this->centsToMoney(
                $eligibleSubtotalCents + $deliveryFeeCents - $freeDeliveryDiscountCents
            ),
            'minimum_order_enabled' => $minimumEnabled,
            'minimum_order_amount' => $this->centsToMoney($minimumCents),
            'minimum_order_met' => $eligibleSubtotalCents >= $minimumCents,
            'eligible_location_count' => count($eligibleLocations),
            'can_submit' => $eligibleSubtotalCents >= $minimumCents && $eligibleLocations !== [],
        ];
    }

    public function checkout(
        User $user,
        int $addressId,
        string $method,
        ?int $managerOverrideLocationId = null,
        ?int $managerOverrideEmployeeId = null,
        array $promotionCodes = [],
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

        if (! $address
            || $address->latitude === null
            || $address->longitude === null
            || $address->map_pin_confirmed_at === null) {
            throw ValidationException::withMessages([
                'address_id' => 'A confirmed geocoded delivery address is required.',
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

        $promotionItems = $cart->items->map(fn ($item): array => [
            'product_id' => (int) $item->product_id,
            'quantity' => (int) $item->quantity,
            'unit_price_cents' => $this->moneyToCents((string) $item->product->base_price),
        ])->all();
        $promotionCalculation = $this->promotions->calculate(
            (int) $profile->id,
            $promotionItems,
            $promotionCodes,
            $deliveryFeeCents,
        );
        $foodSubtotalAfterDiscount = $foodSubtotalCents
            - $promotionCalculation['product_discount_cents'];

        $minimumEnabled = DB::table('app_settings')
            ->where('key', 'minimum_order_enabled')
            ->value('value') === 'true';
        if ($minimumEnabled) {
            $minimumValue = DB::table('app_settings')
                ->where('key', 'minimum_order_amount')
                ->value('value');
            $minimumCents = $this->moneyToCents((string) ($minimumValue ?? '0'));
            if ($foodSubtotalAfterDiscount < $minimumCents) {
                throw ValidationException::withMessages([
                    'cart' => 'The eligible food subtotal does not meet the minimum order amount.',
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
            $destinations = [];
            foreach ($candidateRows as $candidate) {
                $destinations[] = [
                    'inventory_account_id' => (int) $candidate->inventory_account_id,
                    'location_id' => (int) $candidate->location_id,
                    'mobile_cart_id' => $candidate->mobile_cart_id === null
                        ? null
                        : (int) $candidate->mobile_cart_id,
                    'longitude' => (float) $candidate->longitude,
                    'latitude' => (float) $candidate->latitude,
                ];
            }

            try {
                $routingResults = $this->routing->motorcycleDistances(
                    (float) $address->longitude,
                    (float) $address->latitude,
                    $destinations,
                );
            } catch (RuntimeException) {
                throw ValidationException::withMessages([
                    'location' => 'Routing is unavailable. An authorized Manager must select an eligible location or checkout will remain unavailable.',
                ]);
            }

            if ($routingResults === []) {
                throw ValidationException::withMessages([
                    'location' => 'No valid motorcycle route is available.',
                ]);
            }

            usort(
                $routingResults,
                static function ($left, $right): int {
                    $distanceComparison = $left->distanceMeters <=> $right->distanceMeters;
                    if ($distanceComparison !== 0) {
                        return $distanceComparison;
                    }

                    return $left->inventoryAccountId <=> $right->inventoryAccountId;
                },
            );

            $winner = $routingResults[0];
            $routingDistance = $winner->distanceMeters;
            $selected = collect($candidateRows)->first(
                fn (object $row): bool => (int) $row->inventory_account_id === $winner->inventoryAccountId
            );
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
            $foodSubtotalCents,
            $promotionCodes,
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
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->whereNotNull('map_pin_confirmed_at')
                ->lockForUpdate()
                ->first();
            if (! $lockedAddress) {
                throw ValidationException::withMessages([
                    'address_id' => 'The confirmed delivery address is invalid.',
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
            $lockedPromotionItems = [];
            foreach ($lockedItems as $item) {
                $unitPriceCents = $this->moneyToCents((string) $item->base_price);
                $recalculatedSubtotal += $unitPriceCents * (int) $item->quantity;
                $lockedPromotionItems[] = [
                    'product_id' => (int) $item->product_id,
                    'quantity' => (int) $item->quantity,
                    'unit_price_cents' => $unitPriceCents,
                ];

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

            $recalculatedPromotion = $this->promotions->calculate(
                (int) $profile->id,
                $lockedPromotionItems,
                $promotionCodes,
                $lockedDeliveryFeeCents,
                lockPromotions: true,
            );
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
                if ($recalculatedSubtotal - $recalculatedPromotion['product_discount_cents'] < $minimumCents) {
                    throw ValidationException::withMessages([
                        'cart' => 'The eligible food subtotal does not meet the minimum order amount.',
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

            $productDiscountCents = $recalculatedPromotion['product_discount_cents'];
            $freeDeliveryDiscountCents = $recalculatedPromotion['free_delivery_discount_cents'];
            $finalTotalCents = $recalculatedSubtotal
                - $productDiscountCents
                + $lockedDeliveryFeeCents
                - $freeDeliveryDiscountCents;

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
                'product_discount_snapshot' => $this->centsToMoney($productDiscountCents),
                'delivery_fee_snapshot' => $this->centsToMoney($lockedDeliveryFeeCents),
                'free_delivery_discount_snapshot' => $this->centsToMoney($freeDeliveryDiscountCents),
                'final_total_snapshot' => $this->centsToMoney($finalTotalCents),
                'gcash_deadline_at' => $gcashDeadlineAt,
                'submitted_at' => now(),
                'completed_at' => null,
                'cancelled_at' => null,
                'expired_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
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

            foreach ($recalculatedPromotion['snapshots'] as $promotionSnapshot) {
                DB::table('order_promotions')->insert([
                    'order_id' => $orderId,
                    ...$promotionSnapshot,
                    'created_at' => now(),
                ]);
                DB::table('promotion_usages')->insert([
                    'promotion_id' => $promotionSnapshot['promotion_id'],
                    'order_id' => $orderId,
                    'customer_profile_id' => $profile->id,
                    'used_at' => now(),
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
                'reason' => $assignmentMethod === 'manager_override'
                    ? 'Manager routing fallback override'
                    : 'Automatic motorcycle road-distance assignment',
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
                'product_discount' => $this->centsToMoney($productDiscountCents),
                'delivery_fee' => $this->centsToMoney($lockedDeliveryFeeCents),
                'free_delivery_discount' => $this->centsToMoney($freeDeliveryDiscountCents),
                'assignment_method' => $assignmentMethod,
            ];
        });
    }

    private function eligibleCandidates(array $requiredIngredients): array
    {
        $rows = DB::table('inventory_accounts')
            ->leftJoin('locations', 'locations.id', '=', 'inventory_accounts.location_id')
            ->leftJoin('mobile_carts', 'mobile_carts.id', '=', 'inventory_accounts.mobile_cart_id')
            ->leftJoin('cart_deployments', 'cart_deployments.mobile_cart_id', '=', 'mobile_carts.id')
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
                'mobile_carts.latitude as cart_latitude',
                'mobile_carts.longitude as cart_longitude',
                'cart_deployments.location_id as deployment_location_id',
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
                : $row->cart_latitude;
            $longitude = $mobileCartId === null
                ? $row->branch_longitude
                : $row->cart_longitude;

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
                'latitude' => (float) $latitude,
                'longitude' => (float) $longitude,
            ];
        }

        return $candidates;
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
