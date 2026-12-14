<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class InventoryReservationService
{
    public function releaseOrderReservations(
        int $orderId,
        string $actorType,
        int $actorId,
        string $reason,
    ): void {
        $this->transitionActiveReservations($orderId, $actorType, $actorId, $reason, false);
    }

    public function commitOrderReservations(
        int $orderId,
        int $employeeId,
    ): void {
        $this->transitionActiveReservations(
            $orderId,
            'employee',
            $employeeId,
            'Kitchen preparation started',
            true,
        );
    }

    private function transitionActiveReservations(
        int $orderId,
        string $actorType,
        int $actorId,
        string $reason,
        bool $commit,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Inventory reservation transitions require an active transaction.');
        }

        $references = DB::table('inventory_reservations as reservations')
            ->join('inventory_accounts as accounts', function ($join): void {
                $join->on('accounts.mobile_cart_id', '=', 'reservations.mobile_cart_id')
                    ->orOn(function ($query): void {
                        $query->on('accounts.location_id', '=', 'reservations.location_id')
                            ->whereNull('reservations.mobile_cart_id')
                            ->whereNull('accounts.mobile_cart_id');
                    });
            })
            ->where('reservations.order_id', $orderId)
            ->where('reservations.status', 'active')
            ->select([
                'reservations.id as reservation_id',
                'reservations.ingredient_id',
                'reservations.reserved_quantity',
                'accounts.id as inventory_account_id',
            ])
            ->orderBy('accounts.id')
            ->orderBy('reservations.ingredient_id')
            ->orderBy('reservations.id')
            ->get();

        if ($references->isEmpty()) {
            return;
        }

        $balances = [];
        foreach ($references as $reference) {
            $key = $reference->inventory_account_id.':'.$reference->ingredient_id;
            if (isset($balances[$key])) {
                continue;
            }
            $balance = DB::table('inventory_balances')
                ->where('inventory_account_id', $reference->inventory_account_id)
                ->where('ingredient_id', $reference->ingredient_id)
                ->lockForUpdate()
                ->first();
            if (! $balance) {
                throw ValidationException::withMessages([
                    'inventory' => 'An inventory balance for an active reservation is missing.',
                ]);
            }
            $balances[$key] = $balance;
        }

        $reservations = [];
        foreach ($references as $reference) {
            $reservation = DB::table('inventory_reservations')
                ->where('id', $reference->reservation_id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            if (! $reservation) {
                throw ValidationException::withMessages([
                    'inventory' => 'An active reservation changed while the order was being processed.',
                ]);
            }
            $reservations[] = [$reservation, (int) $reference->inventory_account_id];
        }

        foreach ($reservations as [$reservation, $accountId]) {
            $balanceKey = $accountId.':'.$reservation->ingredient_id;
            $balance = $balances[$balanceKey];
            $quantityMicros = InventoryQuantity::toMicros((string) $reservation->reserved_quantity);
            $onHandBefore = InventoryQuantity::toMicros((string) $balance->on_hand_quantity);
            $reservedBefore = InventoryQuantity::toMicros((string) $balance->reserved_quantity);
            if ($reservedBefore < $quantityMicros
                || ($commit && $onHandBefore < $quantityMicros)) {
                throw ValidationException::withMessages([
                    'inventory' => 'The active reservation does not match its inventory balance.',
                ]);
            }

            $onHandAfter = $commit ? $onHandBefore - $quantityMicros : $onHandBefore;
            $reservedAfter = $reservedBefore - $quantityMicros;
            DB::table('inventory_balances')
                ->where('id', $balance->id)
                ->update([
                    'on_hand_quantity' => InventoryQuantity::fromMicros($onHandAfter),
                    'reserved_quantity' => InventoryQuantity::fromMicros($reservedAfter),
                    'updated_at' => now(),
                ]);

            DB::table('inventory_reservations')
                ->where('id', $reservation->id)
                ->update([
                    'status' => $commit ? 'committed' : 'released',
                    'committed_at' => $commit ? now() : null,
                    'released_at' => $commit ? null : now(),
                    'release_reason' => $commit ? null : $reason,
                    'updated_at' => now(),
                ]);

            DB::table('inventory_transactions')->insert([
                'inventory_account_id' => $accountId,
                'ingredient_id' => $reservation->ingredient_id,
                'order_reference' => $reservation->order_reference,
                'transaction_type' => $commit ? 'reservation_commit' : 'reservation_release',
                'quantity_change' => InventoryQuantity::fromMicros(-$quantityMicros),
                'on_hand_before' => InventoryQuantity::fromMicros($onHandBefore),
                'on_hand_after' => InventoryQuantity::fromMicros($onHandAfter),
                'reserved_before' => InventoryQuantity::fromMicros($reservedBefore),
                'reserved_after' => InventoryQuantity::fromMicros($reservedAfter),
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'occurred_at' => now(),
                'reason' => $reason,
            ]);

            $balance->on_hand_quantity = InventoryQuantity::fromMicros($onHandAfter);
            $balance->reserved_quantity = InventoryQuantity::fromMicros($reservedAfter);
        }
    }
}
