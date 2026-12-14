<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Employee;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ManagerInventoryMovementService
{
    private const MAX_QUANTITY_MICROS = 999_999_999_999;

    public function receive(
        Employee $manager,
        int $inventoryAccountId,
        int $ingredientId,
        string $quantity,
        string $reason,
    ): array {
        $this->requireManager($manager);
        $quantityMicros = $this->positiveQuantity($quantity);
        $reason = $this->requiredReason($reason);

        return DB::transaction(function () use (
            $manager,
            $inventoryAccountId,
            $ingredientId,
            $quantityMicros,
            $reason,
        ): array {
            $this->lockActiveManager($manager);
            $accounts = $this->lockAccounts([$inventoryAccountId]);
            if ($accounts[$inventoryAccountId]->mobile_cart_id !== null) {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'Restock a mobile cart by transferring stock from the permanent branch.',
                ]);
            }
            $this->lockActiveIngredient($ingredientId);
            $balances = $this->lockBalances([(int) $accounts[$inventoryAccountId]->id], $ingredientId);
            $balance = $balances->get($inventoryAccountId);
            $onHandBefore = InventoryQuantity::toMicros((string) $balance->on_hand_quantity);
            $reserved = InventoryQuantity::toMicros((string) $balance->reserved_quantity);
            $onHandAfter = $onHandBefore + $quantityMicros;
            $this->assertQuantityRange($onHandAfter);

            DB::table('inventory_balances')->where('id', $balance->id)->update([
                'on_hand_quantity' => InventoryQuantity::fromMicros($onHandAfter),
                'updated_at' => now(),
            ]);
            $movementReference = (string) Str::uuid();
            $transactionId = $this->recordTransaction(
                (int) $accounts[$inventoryAccountId]->id,
                $ingredientId,
                'receipt',
                $quantityMicros,
                $onHandBefore,
                $onHandAfter,
                $reserved,
                $reserved,
                $manager,
                $reason,
                $movementReference,
            );

            return [
                'transaction_ids' => [$transactionId],
                'movement_reference' => $movementReference,
                'message' => 'Inventory receipt recorded.',
            ];
        });
    }

    public function transfer(
        Employee $manager,
        int $sourceAccountId,
        int $targetAccountId,
        int $ingredientId,
        string $quantity,
        string $reason,
    ): array {
        $this->requireManager($manager);
        $quantityMicros = $this->positiveQuantity($quantity);
        $reason = $this->requiredReason($reason);
        if ($sourceAccountId === $targetAccountId) {
            throw ValidationException::withMessages([
                'target_inventory_account_id' => 'Choose a different destination inventory account.',
            ]);
        }

        return DB::transaction(function () use (
            $manager,
            $sourceAccountId,
            $targetAccountId,
            $ingredientId,
            $quantityMicros,
            $reason,
        ): array {
            $this->lockActiveManager($manager);
            $accounts = $this->lockAccounts([$sourceAccountId, $targetAccountId]);
            $targetAccount = $accounts[$targetAccountId];
            if ($targetAccount->mobile_cart_id !== null) {
                $sourceAccount = $accounts[$sourceAccountId];
                $sourceLocation = $sourceAccount->location_id === null
                    ? null
                    : DB::table('locations')
                        ->where('id', $sourceAccount->location_id)
                        ->first(['location_type', 'status']);
                if ($sourceLocation?->location_type !== 'permanent_branch'
                    || $sourceLocation?->status !== 'active') {
                    throw ValidationException::withMessages([
                        'source_inventory_account_id' => 'Mobile carts must be restocked from an active permanent branch inventory account.',
                    ]);
                }
            }
            $this->lockActiveIngredient($ingredientId);
            $balances = $this->lockBalances(
                [(int) $accounts[$sourceAccountId]->id, (int) $accounts[$targetAccountId]->id],
                $ingredientId,
            );
            $source = $balances->get($sourceAccountId);
            $target = $balances->get($targetAccountId);
            $sourceOnHand = InventoryQuantity::toMicros((string) $source->on_hand_quantity);
            $sourceReserved = InventoryQuantity::toMicros((string) $source->reserved_quantity);
            $targetOnHand = InventoryQuantity::toMicros((string) $target->on_hand_quantity);
            $targetReserved = InventoryQuantity::toMicros((string) $target->reserved_quantity);
            if ($quantityMicros > $sourceOnHand - $sourceReserved) {
                throw ValidationException::withMessages([
                    'quantity' => 'A transfer cannot use stock already reserved for orders.',
                ]);
            }

            $sourceOnHandAfter = $sourceOnHand - $quantityMicros;
            $targetOnHandAfter = $targetOnHand + $quantityMicros;
            $this->assertQuantityRange($targetOnHandAfter);
            $now = now();
            DB::table('inventory_balances')->where('id', $source->id)->update([
                'on_hand_quantity' => InventoryQuantity::fromMicros($sourceOnHandAfter),
                'updated_at' => $now,
            ]);
            DB::table('inventory_balances')->where('id', $target->id)->update([
                'on_hand_quantity' => InventoryQuantity::fromMicros($targetOnHandAfter),
                'updated_at' => $now,
            ]);

            $movementReference = (string) Str::uuid();
            $sourceTransactionId = $this->recordTransaction(
                (int) $accounts[$sourceAccountId]->id,
                $ingredientId,
                'transfer_out',
                -$quantityMicros,
                $sourceOnHand,
                $sourceOnHandAfter,
                $sourceReserved,
                $sourceReserved,
                $manager,
                'Transfer to account #'.$targetAccountId.': '.$reason,
                $movementReference,
            );
            $targetTransactionId = $this->recordTransaction(
                (int) $accounts[$targetAccountId]->id,
                $ingredientId,
                'transfer_in',
                $quantityMicros,
                $targetOnHand,
                $targetOnHandAfter,
                $targetReserved,
                $targetReserved,
                $manager,
                'Transfer from account #'.$sourceAccountId.': '.$reason,
                $movementReference,
            );

            return [
                'transaction_ids' => [$sourceTransactionId, $targetTransactionId],
                'movement_reference' => $movementReference,
                'message' => 'Inventory transfer recorded.',
            ];
        });
    }

    public function adjustCount(
        Employee $manager,
        int $inventoryAccountId,
        int $ingredientId,
        string $countedQuantity,
        string $reason,
    ): array {
        $this->requireManager($manager);
        $countedMicros = $this->nonNegativeQuantity($countedQuantity, 'counted_quantity');
        $reason = $this->requiredReason($reason);

        return DB::transaction(function () use (
            $manager,
            $inventoryAccountId,
            $ingredientId,
            $countedMicros,
            $reason,
        ): array {
            $this->lockActiveManager($manager);
            $accounts = $this->lockAccounts([$inventoryAccountId]);
            $this->lockActiveIngredient($ingredientId);
            $balances = $this->lockBalances([(int) $accounts[$inventoryAccountId]->id], $ingredientId);
            $balance = $balances->get($inventoryAccountId);
            $onHandBefore = InventoryQuantity::toMicros((string) $balance->on_hand_quantity);
            $reserved = InventoryQuantity::toMicros((string) $balance->reserved_quantity);
            if ($countedMicros < $reserved) {
                throw ValidationException::withMessages([
                    'counted_quantity' => 'A count adjustment cannot reduce on-hand stock below order reservations.',
                ]);
            }

            $quantityChange = $countedMicros - $onHandBefore;
            if ($quantityChange === 0) {
                return [
                    'adjusted' => false,
                    'transaction_ids' => [],
                    'movement_reference' => null,
                    'quantity_change' => '0.000000',
                    'message' => 'The count matches the current balance; no adjustment was needed.',
                ];
            }

            $now = now();
            DB::table('inventory_balances')->where('id', $balance->id)->update([
                'on_hand_quantity' => InventoryQuantity::fromMicros($countedMicros),
                'updated_at' => $now,
            ]);
            $movementReference = (string) Str::uuid();
            $transactionId = $this->recordTransaction(
                (int) $accounts[$inventoryAccountId]->id,
                $ingredientId,
                'adjustment',
                $quantityChange,
                $onHandBefore,
                $countedMicros,
                $reserved,
                $reserved,
                $manager,
                $reason,
                $movementReference,
            );

            return [
                'adjusted' => true,
                'transaction_ids' => [$transactionId],
                'movement_reference' => $movementReference,
                'quantity_change' => InventoryQuantity::fromMicros($quantityChange),
                'message' => 'Stock count adjustment recorded.',
            ];
        });
    }

    private function lockAccounts(array $accountIds): Collection
    {
        sort($accountIds, SORT_NUMERIC);
        $accounts = DB::table('inventory_accounts')
            ->whereIn('id', $accountIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        if ($accounts->count() !== count($accountIds)) {
            throw ValidationException::withMessages([
                'inventory_account_id' => 'An inventory account does not exist.',
            ]);
        }
        foreach ($accounts as $account) {
            if (! (bool) $account->is_active) {
                throw ValidationException::withMessages([
                    'inventory_account_id' => 'Stock operations require active inventory accounts.',
                ]);
            }
        }

        return $accounts;
    }

    private function lockActiveIngredient(int $ingredientId): void
    {
        $ingredient = DB::table('ingredients')
            ->where('id', $ingredientId)
            ->lockForUpdate()
            ->first();
        if (! $ingredient || ! (bool) $ingredient->is_active) {
            throw ValidationException::withMessages([
                'ingredient_id' => 'Choose an existing active ingredient.',
            ]);
        }
    }

    private function lockBalances(array $accountIds, int $ingredientId): Collection
    {
        sort($accountIds, SORT_NUMERIC);
        foreach ($accountIds as $accountId) {
            DB::table('inventory_balances')->insertOrIgnore([
                'inventory_account_id' => $accountId,
                'ingredient_id' => $ingredientId,
                'on_hand_quantity' => '0.000000',
                'reserved_quantity' => '0.000000',
                'updated_at' => now(),
            ]);
        }

        $balances = DB::table('inventory_balances')
            ->whereIn('inventory_account_id', $accountIds)
            ->where('ingredient_id', $ingredientId)
            ->orderBy('inventory_account_id')
            ->orderBy('ingredient_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('inventory_account_id');
        if ($balances->count() !== count($accountIds)) {
            throw ValidationException::withMessages([
                'inventory' => 'An inventory balance could not be locked.',
            ]);
        }

        return $balances;
    }

    private function recordTransaction(
        int $accountId,
        int $ingredientId,
        string $type,
        int $quantityChange,
        int $onHandBefore,
        int $onHandAfter,
        int $reservedBefore,
        int $reservedAfter,
        Employee $manager,
        string $reason,
        string $movementReference,
    ): int {
        return (int) DB::table('inventory_transactions')->insertGetId([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'order_reference' => null,
            'movement_reference' => $movementReference,
            'transaction_type' => $type,
            'quantity_change' => InventoryQuantity::fromMicros($quantityChange),
            'on_hand_before' => InventoryQuantity::fromMicros($onHandBefore),
            'on_hand_after' => InventoryQuantity::fromMicros($onHandAfter),
            'reserved_before' => InventoryQuantity::fromMicros($reservedBefore),
            'reserved_after' => InventoryQuantity::fromMicros($reservedAfter),
            'actor_type' => 'employee',
            'actor_id' => $manager->id,
            'occurred_at' => now(),
            'reason' => $reason,
        ]);
    }

    private function positiveQuantity(string $quantity): int
    {
        $micros = $this->nonNegativeQuantity($quantity);
        if ($micros === 0) {
            throw ValidationException::withMessages([
                'quantity' => 'Enter a quantity greater than zero.',
            ]);
        }

        return $micros;
    }

    private function nonNegativeQuantity(string $quantity, string $field = 'quantity'): int
    {
        try {
            $micros = InventoryQuantity::toMicros($quantity);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([
                $field => 'Quantities must have no more than six decimal places.',
            ]);
        }
        if ($micros < 0 || $micros > self::MAX_QUANTITY_MICROS) {
            throw ValidationException::withMessages([
                $field => 'The quantity is outside the supported range.',
            ]);
        }

        return $micros;
    }

    private function assertQuantityRange(int $quantity): void
    {
        if ($quantity < 0 || $quantity > self::MAX_QUANTITY_MICROS) {
            throw ValidationException::withMessages([
                'quantity' => 'The resulting inventory quantity is outside the supported range.',
            ]);
        }
    }

    private function requiredReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A reason is required for inventory movements.',
            ]);
        }

        return $reason;
    }

    private function requireManager(Employee $manager): void
    {
        abort_unless(
            $manager->terminated_at === null && $manager->hasRole('manager'),
            403,
            'An active Manager account is required for stock operations.',
        );
    }

    private function lockActiveManager(Employee $manager): void
    {
        $lockedManager = Employee::query()
            ->whereKey($manager->id)
            ->lockForUpdate()
            ->first();
        abort_unless(
            $lockedManager !== null
                && $lockedManager->terminated_at === null
                && $lockedManager->hasRole('manager'),
            403,
            'An active Manager account is required for stock operations.',
        );
    }
}
