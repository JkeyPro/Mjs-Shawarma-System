<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Employee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ManagerOrderAssignmentService
{
    public function __construct(
        private readonly CartDeploymentLockCoordinator $deploymentLocks,
        private readonly NotificationService $notifications,
    ) {}

    public function reassign(
        int $orderId,
        Employee $manager,
        int $inventoryAccountId,
        string $reason,
    ): array {
        if ($manager->terminated_at !== null || ! $manager->hasRole('manager')) {
            abort(403, 'An active Manager account is required to reassign orders.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A reason is required to reassign an order.',
            ]);
        }

        return DB::transaction(function () use (
            $orderId,
            $manager,
            $inventoryAccountId,
            $reason,
        ): array {
            $order = DB::table('orders')
                ->where('id', $orderId)
                ->lockForUpdate()
                ->first();
            if (! $order) {
                abort(404);
            }
            if ($order->order_channel !== 'online'
                || ! in_array($order->status, ['pending_payment', 'confirmed'], true)
                || ! in_array($order->payment_status, ['unpaid', 'pending_verification', 'paid'], true)) {
                throw ValidationException::withMessages([
                    'order' => 'Only active online orders can be reassigned before preparation.',
                ]);
            }

            $sourceAccountQuery = DB::table('inventory_accounts')->whereNull('location_id');
            if ($order->assigned_mobile_cart_id === null) {
                $sourceAccountQuery = DB::table('inventory_accounts')
                    ->where('location_id', $order->assigned_location_id)
                    ->whereNull('mobile_cart_id');
            } else {
                $sourceAccountQuery = $sourceAccountQuery
                    ->where('mobile_cart_id', $order->assigned_mobile_cart_id);
            }
            $sourceAccount = $sourceAccountQuery->first();
            if (! $sourceAccount) {
                throw ValidationException::withMessages([
                    'inventory' => 'The current order inventory account could not be found.',
                ]);
            }

            $targetAccount = DB::table('inventory_accounts')
                ->where('id', $inventoryAccountId)
                ->first();
            if (! $targetAccount || ! $targetAccount->is_active) {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'Choose an active inventory account.',
                ]);
            }
            if ((int) $targetAccount->id === (int) $sourceAccount->id) {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'Choose a different eligible location.',
                ]);
            }

            $activeReferences = DB::table('inventory_reservations')
                ->where('order_id', $orderId)
                ->where('status', 'active')
                ->orderBy('ingredient_id')
                ->orderBy('id')
                ->get([
                    'id',
                    'order_reference',
                    'location_id',
                    'mobile_cart_id',
                    'ingredient_id',
                    'reserved_quantity',
                ]);
            if ($activeReferences->isEmpty()) {
                throw ValidationException::withMessages([
                    'inventory' => 'The order has no active ingredient reservations to transfer.',
                ]);
            }
            foreach ($activeReferences as $reservation) {
                if ((int) $reservation->location_id !== (int) $order->assigned_location_id
                    || (int) ($reservation->mobile_cart_id ?? 0)
                        !== (int) ($order->assigned_mobile_cart_id ?? 0)) {
                    throw ValidationException::withMessages([
                        'inventory' => 'The active reservations do not match the order assignment.',
                    ]);
                }
            }

            $targetLocationId = $targetAccount->location_id === null
                ? null
                : (int) $targetAccount->location_id;
            $targetCartId = $targetAccount->mobile_cart_id === null
                ? null
                : (int) $targetAccount->mobile_cart_id;
            if (($targetLocationId === null) === ($targetCartId === null)) {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'The selected inventory account is not associated with an eligible location.',
                ]);
            }

            $deploymentReferences = collect();
            if ($targetCartId !== null) {
                $deploymentReferences = DB::table('cart_deployments')
                    ->where('mobile_cart_id', $targetCartId)
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->get(['id', 'location_id', 'mobile_cart_id']);
                if ($deploymentReferences->count() !== 1) {
                    throw ValidationException::withMessages([
                        'inventory_account_id' => 'The selected mobile cart has no single active deployment.',
                    ]);
                }
                $targetLocationId = (int) $deploymentReferences->first()->location_id;
            }

            $mobileCartIds = array_values(array_filter([
                $order->assigned_mobile_cart_id === null
                    ? null
                    : (int) $order->assigned_mobile_cart_id,
                $targetCartId,
            ]));
            if ($mobileCartIds !== []) {
                $deploymentReferences = DB::table('cart_deployments')
                    ->whereIn('mobile_cart_id', $mobileCartIds)
                    ->whereIn('status', ['planned', 'active'])
                    ->orderBy('id')
                    ->get(['id', 'location_id', 'mobile_cart_id', 'status']);
            }

            $locationIds = array_values(array_unique(array_merge(
                [(int) $order->assigned_location_id, (int) $targetLocationId],
                $deploymentReferences->pluck('location_id')->map(
                    static fn ($id): int => (int) $id,
                )->all(),
            )));
            $deploymentIds = $deploymentReferences->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $expectedParents = $deploymentReferences->mapWithKeys(
                static fn ($deployment): array => [
                    (int) $deployment->id => [
                        'location_id' => (int) $deployment->location_id,
                        'mobile_cart_id' => (int) $deployment->mobile_cart_id,
                    ],
                ],
            )->all();
            $locked = $this->deploymentLocks->acquire(new CartDeploymentLockPlan(
                locationIds: $locationIds,
                mobileCartIds: $mobileCartIds,
                cartDeploymentIds: $deploymentIds,
                expectedDeploymentParents: $expectedParents,
            ));

            $targetLocation = $locked->locations[$targetLocationId] ?? null;
            if (! $targetLocation || $targetLocation->status !== 'active') {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'The selected location is not active.',
                ]);
            }
            if ($targetCartId !== null) {
                $targetCart = $locked->mobileCarts[$targetCartId] ?? null;
                $targetDeployment = $deploymentReferences
                    ->first(fn ($deployment): bool => (int) $deployment->mobile_cart_id === $targetCartId
                        && $deployment->status === 'active');
                $lockedDeployment = $targetDeployment
                    ? ($locked->cartDeployments[(int) $targetDeployment->id] ?? null)
                    : null;
                $now = now();
                if (! $targetCart
                    || $targetCart->status !== 'in_service'
                    || ! $lockedDeployment
                    || $lockedDeployment->status !== 'active'
                    || $now->lt($lockedDeployment->scheduled_start_at)
                    || $now->gte($lockedDeployment->scheduled_end_at)) {
                    throw ValidationException::withMessages([
                        'inventory_account_id' => 'The selected mobile cart is not in service on an active deployment.',
                    ]);
                }
            }

            $accountIds = [(int) $sourceAccount->id, (int) $targetAccount->id];
            sort($accountIds, SORT_NUMERIC);
            $lockedAccounts = DB::table('inventory_accounts')
                ->whereIn('id', $accountIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $lockedTargetAccount = $lockedAccounts->get($targetAccount->id);
            if (! $lockedTargetAccount || ! (bool) $lockedTargetAccount->is_active) {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'The selected inventory account is no longer active.',
                ]);
            }

            $ingredientIds = $activeReferences->pluck('ingredient_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            $balances = DB::table('inventory_balances')
                ->whereIn('inventory_account_id', $accountIds)
                ->whereIn('ingredient_id', $ingredientIds)
                ->orderBy('inventory_account_id')
                ->orderBy('ingredient_id')
                ->lockForUpdate()
                ->get()
                ->keyBy(static fn ($balance): string => $balance->inventory_account_id.':'.$balance->ingredient_id);

            $totals = [];
            foreach ($activeReferences as $reservation) {
                $ingredientId = (int) $reservation->ingredient_id;
                $totals[$ingredientId] = ($totals[$ingredientId] ?? 0)
                    + InventoryQuantity::toMicros((string) $reservation->reserved_quantity);
            }
            foreach ($totals as $ingredientId => $quantity) {
                $sourceBalance = $balances->get($sourceAccount->id.':'.$ingredientId);
                $targetBalance = $balances->get($targetAccount->id.':'.$ingredientId);
                if (! $sourceBalance || ! $targetBalance) {
                    throw ValidationException::withMessages([
                        'inventory' => 'An ingredient balance is missing at the current or selected location.',
                    ]);
                }
                $sourceReserved = InventoryQuantity::toMicros((string) $sourceBalance->reserved_quantity);
                $targetAvailable = InventoryQuantity::toMicros((string) $targetBalance->on_hand_quantity)
                    - InventoryQuantity::toMicros((string) $targetBalance->reserved_quantity);
                if ($sourceReserved < $quantity || $targetAvailable < $quantity) {
                    throw ValidationException::withMessages([
                        'inventory' => 'The selected location lacks sufficient available ingredients for the complete order.',
                    ]);
                }
            }

            $lockedReservations = DB::table('inventory_reservations')
                ->whereIn('id', $activeReferences->pluck('id')->all())
                ->where('status', 'active')
                ->orderBy('ingredient_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($lockedReservations->count() !== $activeReferences->count()) {
                throw ValidationException::withMessages([
                    'inventory' => 'The order reservations changed during reassignment.',
                ]);
            }

            $now = now();
            foreach ($totals as $ingredientId => $quantity) {
                $sourceBalance = $balances->get($sourceAccount->id.':'.$ingredientId);
                $targetBalance = $balances->get($targetAccount->id.':'.$ingredientId);
                $sourceOnHand = InventoryQuantity::toMicros((string) $sourceBalance->on_hand_quantity);
                $sourceReservedBefore = InventoryQuantity::toMicros((string) $sourceBalance->reserved_quantity);
                $targetOnHand = InventoryQuantity::toMicros((string) $targetBalance->on_hand_quantity);
                $targetReservedBefore = InventoryQuantity::toMicros((string) $targetBalance->reserved_quantity);
                $sourceReservedAfter = $sourceReservedBefore - $quantity;
                $targetReservedAfter = $targetReservedBefore + $quantity;

                DB::table('inventory_balances')->where('id', $sourceBalance->id)->update([
                    'reserved_quantity' => InventoryQuantity::fromMicros($sourceReservedAfter),
                    'updated_at' => $now,
                ]);
                DB::table('inventory_balances')->where('id', $targetBalance->id)->update([
                    'reserved_quantity' => InventoryQuantity::fromMicros($targetReservedAfter),
                    'updated_at' => $now,
                ]);
                $this->recordInventoryTransfer(
                    (int) $sourceAccount->id,
                    $ingredientId,
                    (string) $order->order_number,
                    -$quantity,
                    $sourceOnHand,
                    $sourceReservedBefore,
                    $sourceReservedAfter,
                    (int) $manager->id,
                    'Manager order reassignment: '.$reason,
                    $now,
                );
                $this->recordInventoryTransfer(
                    (int) $targetAccount->id,
                    $ingredientId,
                    (string) $order->order_number,
                    $quantity,
                    $targetOnHand,
                    $targetReservedBefore,
                    $targetReservedAfter,
                    (int) $manager->id,
                    'Manager order reassignment: '.$reason,
                    $now,
                );
            }

            foreach ($lockedReservations as $reservation) {
                DB::table('inventory_reservations')->where('id', $reservation->id)->update([
                    'status' => 'released',
                    'released_at' => $now,
                    'release_reason' => 'Manager reassigned order inventory: '.$reason,
                    'updated_at' => $now,
                ]);
                DB::table('inventory_reservations')->insert([
                    'order_reference' => $reservation->order_reference,
                    'order_id' => $orderId,
                    'location_id' => $targetLocationId,
                    'mobile_cart_id' => $targetCartId,
                    'ingredient_id' => $reservation->ingredient_id,
                    'reserved_quantity' => $reservation->reserved_quantity,
                    'status' => 'active',
                    'reserved_at' => $now,
                    'committed_at' => null,
                    'released_at' => null,
                    'release_reason' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            DB::table('orders')->where('id', $orderId)->update([
                'assigned_location_id' => $targetLocationId,
                'assigned_mobile_cart_id' => $targetCartId,
                'updated_at' => $now,
            ]);
            DB::table('order_assignment_history')->insert([
                'order_id' => $orderId,
                'previous_location_id' => $order->assigned_location_id,
                'previous_mobile_cart_id' => $order->assigned_mobile_cart_id,
                'new_location_id' => $targetLocationId,
                'new_mobile_cart_id' => $targetCartId,
                'inventory_account_id' => $targetAccount->id,
                'manager_employee_id' => $manager->id,
                'assigned_by_employee_id' => $manager->id,
                'assignment_method' => 'manager_override',
                'provider' => null,
                'routing_profile' => null,
                'returned_road_distance_meters' => null,
                'reason' => $reason,
                'occurred_at' => $now,
            ]);
            $this->notifications->notifyCustomer(
                $orderId,
                'order_reassigned',
                'Order location updated',
                'A Manager reassigned your order to another eligible location.',
            );
            $this->notifications->notifyStaffForOrder(
                $orderId,
                'order_reassigned',
                'Order reassigned',
                'A Manager reassigned this order to your location.',
            );

            return [
                'order_id' => $orderId,
                'assigned_location_id' => $targetLocationId,
                'assigned_mobile_cart_id' => $targetCartId,
                'inventory_account_id' => (int) $targetAccount->id,
            ];
        });
    }

    private function recordInventoryTransfer(
        int $accountId,
        int $ingredientId,
        string $orderReference,
        int $quantityChange,
        int $onHand,
        int $reservedBefore,
        int $reservedAfter,
        int $actorId,
        string $reason,
        Carbon $occurredAt,
    ): void {
        DB::table('inventory_transactions')->insert([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'order_reference' => $orderReference,
            'transaction_type' => $quantityChange > 0
                ? 'reservation'
                : 'reservation_release',
            'quantity_change' => InventoryQuantity::fromMicros($quantityChange),
            'on_hand_before' => InventoryQuantity::fromMicros($onHand),
            'on_hand_after' => InventoryQuantity::fromMicros($onHand),
            'reserved_before' => InventoryQuantity::fromMicros($reservedBefore),
            'reserved_after' => InventoryQuantity::fromMicros($reservedAfter),
            'actor_type' => 'employee',
            'actor_id' => $actorId,
            'occurred_at' => $occurredAt,
            'reason' => $reason,
        ]);
    }
}
