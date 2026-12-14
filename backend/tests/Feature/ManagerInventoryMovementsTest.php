<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\ManagerInventoryMovementService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerInventoryMovementsTest extends TestCase
{
    use DatabaseMigrations;

    public function test_manager_can_receive_stock_and_preserves_a_ledger_snapshot(): void
    {
        [$manager] = $this->createEmployee('manager');
        [$accountId, $ingredientId] = $this->createInventory(onHand: '8.000000', reserved: '3.000000');

        $this->actingAs($manager)
            ->postJson('/api/manager/inventory/receipts', [
                'inventory_account_id' => $accountId,
                'ingredient_id' => $ingredientId,
                'quantity' => '2.500000',
                'reason' => 'Supplier delivery',
            ])
            ->assertCreated()
            ->assertJsonPath('message', 'Inventory receipt recorded.');

        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '10.500000',
            'reserved_quantity' => '3.000000',
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'inventory_account_id' => $accountId,
            'transaction_type' => 'receipt',
            'quantity_change' => '2.500000',
            'on_hand_before' => '8.000000',
            'on_hand_after' => '10.500000',
            'reserved_before' => '3.000000',
            'reserved_after' => '3.000000',
            'actor_id' => $manager->employee->id,
            'reason' => 'Supplier delivery',
        ]);
    }

    public function test_manager_transfer_moves_only_available_quantity_and_links_both_ledger_entries(): void
    {
        [$manager] = $this->createEmployee('manager');
        [$sourceAccountId, $ingredientId] = $this->createInventory(
            onHand: '10.000000',
            reserved: '4.000000',
        );
        $targetAccountId = $this->createAccount();
        $this->createBalance($targetAccountId, $ingredientId, '1.000000', '1.000000');

        $response = $this->actingAs($manager)
            ->postJson('/api/manager/inventory/transfers', [
                'source_inventory_account_id' => $sourceAccountId,
                'target_inventory_account_id' => $targetAccountId,
                'ingredient_id' => $ingredientId,
                'quantity' => '6.000000',
                'reason' => 'Balance stock between locations',
            ])
            ->assertCreated()
            ->assertJsonPath('message', 'Inventory transfer recorded.');

        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $sourceAccountId,
            'on_hand_quantity' => '4.000000',
            'reserved_quantity' => '4.000000',
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $targetAccountId,
            'on_hand_quantity' => '7.000000',
            'reserved_quantity' => '1.000000',
        ]);

        $reference = $response->json('movement_reference');
        $this->assertNotEmpty($reference);
        $entries = DB::table('inventory_transactions')
            ->where('movement_reference', $reference)
            ->orderBy('inventory_account_id')
            ->get();
        $this->assertCount(2, $entries);
        $this->assertSame(['transfer_out', 'transfer_in'], $entries->pluck('transaction_type')->all());
        $this->assertSame(['-6.000000', '6.000000'], $entries->pluck('quantity_change')->all());

        $this->actingAs($manager)
            ->postJson('/api/manager/inventory/transfers', [
                'source_inventory_account_id' => $sourceAccountId,
                'target_inventory_account_id' => $targetAccountId,
                'ingredient_id' => $ingredientId,
                'quantity' => '0.000001',
                'reason' => 'Exceeds available stock',
            ])
            ->assertUnprocessable();
        $this->assertSame(2, DB::table('inventory_transactions')->count());
    }

    public function test_cart_restock_transfers_from_a_permanent_branch_and_direct_receipts_are_rejected(): void
    {
        [$manager] = $this->createEmployee('manager');
        [$branchAccountId, $ingredientId] = $this->createInventory(onHand: '12.000000', reserved: '2.000000');
        $cartAccountId = $this->createCartAccount();

        $this->actingAs($manager)
            ->postJson('/api/manager/inventory/receipts', [
                'inventory_account_id' => $cartAccountId,
                'ingredient_id' => $ingredientId,
                'quantity' => '3.000000',
                'reason' => 'Direct cart receipt should not bypass the branch inventory',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('inventory_account_id');

        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $branchAccountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '12.000000',
        ]);
        $this->assertDatabaseMissing('inventory_balances', [
            'inventory_account_id' => $cartAccountId,
            'ingredient_id' => $ingredientId,
        ]);
        $this->assertDatabaseCount('inventory_transactions', 0);

        $response = $this->postJson('/api/manager/inventory/transfers', [
            'source_inventory_account_id' => $branchAccountId,
            'target_inventory_account_id' => $cartAccountId,
            'ingredient_id' => $ingredientId,
            'quantity' => '5.000000',
            'reason' => 'Cart replenishment',
        ])
            ->assertCreated()
            ->assertJsonPath('message', 'Inventory transfer recorded.');

        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $branchAccountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '7.000000',
            'reserved_quantity' => '2.000000',
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $cartAccountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '5.000000',
            'reserved_quantity' => '0.000000',
        ]);

        $entries = DB::table('inventory_transactions')
            ->where('movement_reference', $response->json('movement_reference'))
            ->get();
        $this->assertCount(2, $entries);
        $this->assertEqualsCanonicalizing(['transfer_out', 'transfer_in'], $entries->pluck('transaction_type')->all());
    }

    public function test_mobile_cart_cannot_be_restocked_from_another_cart_or_non_branch_account(): void
    {
        [$manager] = $this->createEmployee('manager');
        [$branchAccountId, $ingredientId] = $this->createInventory(onHand: '8.000000');
        $sourceCartAccountId = $this->createCartAccount();
        $targetCartAccountId = $this->createCartAccount();
        $this->createBalance($sourceCartAccountId, $ingredientId, '8.000000', '0.000000');

        $this->actingAs($manager)
            ->postJson('/api/manager/inventory/transfers', [
                'source_inventory_account_id' => $sourceCartAccountId,
                'target_inventory_account_id' => $targetCartAccountId,
                'ingredient_id' => $ingredientId,
                'quantity' => '1.000000',
                'reason' => 'Cart to cart',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('source_inventory_account_id');

        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $branchAccountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '8.000000',
        ]);
        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    public function test_manager_count_adjustment_cannot_reduce_stock_below_reservations(): void
    {
        [$manager] = $this->createEmployee('manager');
        [$accountId, $ingredientId] = $this->createInventory(onHand: '8.000000', reserved: '3.000000');

        $this->actingAs($manager)
            ->postJson('/api/manager/inventory/adjustments', [
                'inventory_account_id' => $accountId,
                'ingredient_id' => $ingredientId,
                'counted_quantity' => '2.999999',
                'reason' => 'Physical count',
            ])
            ->assertUnprocessable();
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'on_hand_quantity' => '8.000000',
            'reserved_quantity' => '3.000000',
        ]);
        $this->assertDatabaseCount('inventory_transactions', 0);

        $this->postJson('/api/manager/inventory/adjustments', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'counted_quantity' => '9.250000',
            'reason' => 'Physical count verified',
        ])
            ->assertCreated()
            ->assertJsonPath('quantity_change', '1.250000');
        $this->assertDatabaseHas('inventory_transactions', [
            'transaction_type' => 'adjustment',
            'quantity_change' => '1.250000',
            'on_hand_before' => '8.000000',
            'on_hand_after' => '9.250000',
        ]);
    }

    public function test_cashier_cannot_record_manager_only_inventory_movements(): void
    {
        [$cashier] = $this->createEmployee('cashier');
        [$accountId, $ingredientId] = $this->createInventory();

        $this->actingAs($cashier)
            ->postJson('/api/manager/inventory/receipts', [
                'inventory_account_id' => $accountId,
                'ingredient_id' => $ingredientId,
                'quantity' => '1.000000',
                'reason' => 'Unauthorized receipt',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('inventory_transactions', 0);
    }

    public function test_independent_transactions_cannot_overdraw_inventory_with_concurrent_transfers(): void
    {
        [$manager] = $this->createEmployee('manager');
        [$secondManager] = $this->createEmployee('manager');
        [$sourceAccountId, $ingredientId] = $this->createInventory(onHand: '5.000000', reserved: '0.000000');
        $targetAccountId = $this->createAccount();
        $this->createBalance($targetAccountId, $ingredientId, '0.000000', '0.000000');

        config([
            'database.connections.inventory_movement_concurrency' => config('database.connections.pgsql'),
        ]);
        DB::purge('inventory_movement_concurrency');
        $first = DB::connection('pgsql');
        $second = DB::connection('inventory_movement_concurrency');
        $service = app(ManagerInventoryMovementService::class);
        $arguments = [$manager->employee, $sourceAccountId, $targetAccountId, $ingredientId, '4.000000', 'Concurrent transfer'];
        $concurrentArguments = [
            $secondManager->employee,
            $sourceAccountId,
            $targetAccountId,
            $ingredientId,
            '4.000000',
            'Concurrent transfer',
        ];

        try {
            $first->beginTransaction();
            $service->transfer(...$arguments);

            $second->beginTransaction();
            $second->statement("SET LOCAL lock_timeout = '150ms'");
            DB::setDefaultConnection('inventory_movement_concurrency');
            try {
                $service->transfer(...$concurrentArguments);
                $this->fail('The second independent transaction bypassed the inventory account lock.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) ($exception->errorInfo[0] ?? $exception->getCode()));
            } finally {
                $second->rollBack();
            }

            DB::setDefaultConnection('pgsql');
            $first->commit();
            try {
                $service->transfer(...$concurrentArguments);
                $this->fail('The second transfer unexpectedly used inventory already transferred.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('quantity', $exception->errors());
            }

            $this->assertDatabaseHas('inventory_balances', [
                'inventory_account_id' => $sourceAccountId,
                'on_hand_quantity' => '1.000000',
            ]);
            $this->assertDatabaseHas('inventory_balances', [
                'inventory_account_id' => $targetAccountId,
                'on_hand_quantity' => '4.000000',
            ]);
            $this->assertDatabaseCount('inventory_transactions', 2);
        } finally {
            DB::setDefaultConnection('pgsql');
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
            if ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
            DB::purge('inventory_movement_concurrency');
        }
    }

    private function createEmployee(string $roleName): array
    {
        $now = now();
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $userId = DB::table('users')->insertGetId([
            'name' => ucfirst($roleName),
            'email' => strtolower($roleName).'-inventory-'.$suffix.'@example.test',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => strtoupper($roleName).'-INV-'.$suffix,
            'full_name' => ucfirst($roleName).' Inventory User',
            'hired_at' => $now,
            'terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => DB::table('roles')->where('name', $roleName)->value('id'),
        ]);

        return [User::query()->findOrFail($userId), Employee::query()->findOrFail($employeeId)];
    }

    private function createInventory(
        string $onHand = '0.000000',
        string $reserved = '0.000000',
    ): array {
        $accountId = $this->createAccount();
        $now = now();
        $ingredientId = DB::table('ingredients')->insertGetId([
            'code' => 'INV-MOVE-'.strtoupper(bin2hex(random_bytes(5))),
            'name' => 'Inventory movement ingredient',
            'unit' => 'gram',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->createBalance($accountId, $ingredientId, $onHand, $reserved);

        return [$accountId, $ingredientId];
    }

    private function createAccount(): int
    {
        $now = now();
        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'INV-MOVE-'.strtoupper(bin2hex(random_bytes(5))),
            'name' => 'Inventory movement location',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) DB::table('inventory_accounts')->insertGetId([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function createCartAccount(): int
    {
        $now = now();
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $cartId = DB::table('mobile_carts')->insertGetId([
            'asset_code' => 'CART-'.$suffix,
            'status' => 'in_service',
            'status_changed_at' => $now,
            'retired_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
            'name' => 'Inventory test cart '.$suffix,
            'details' => null,
        ]);

        return (int) DB::table('inventory_accounts')->insertGetId([
            'location_id' => null,
            'mobile_cart_id' => $cartId,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function createBalance(
        int $accountId,
        int $ingredientId,
        string $onHand,
        string $reserved,
    ): void {
        DB::table('inventory_balances')->insert([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => $onHand,
            'reserved_quantity' => $reserved,
            'updated_at' => now(),
        ]);
    }
}
