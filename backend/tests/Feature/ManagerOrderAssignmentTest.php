<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerOrderAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_reassignment_transfers_active_reservations_and_preserves_history(): void
    {
        $fixture = $this->createAssignmentFixture(targetOnHand: '3.000000');

        $this->actingAs($fixture['manager'])
            ->putJson("/api/manager/orders/{$fixture['order_id']}/assignment", [
                'inventory_account_id' => $fixture['target_account_id'],
                'reason' => 'Branch operational issue',
            ])
            ->assertOk()
            ->assertJsonPath('assignment.assigned_location_id', $fixture['target_location_id'])
            ->assertJsonPath('assignment.inventory_account_id', $fixture['target_account_id']);

        $this->assertDatabaseHas('orders', [
            'id' => $fixture['order_id'],
            'assigned_location_id' => $fixture['target_location_id'],
        ]);
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $fixture['order_id'],
            'location_id' => $fixture['source_location_id'],
            'status' => 'released',
            'release_reason' => 'Manager reassigned order inventory: Branch operational issue',
        ]);
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $fixture['order_id'],
            'location_id' => $fixture['target_location_id'],
            'status' => 'active',
            'reserved_quantity' => '2.000000',
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $fixture['source_account_id'],
            'reserved_quantity' => '0.000000',
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $fixture['target_account_id'],
            'reserved_quantity' => '2.000000',
        ]);
        $this->assertDatabaseHas('order_assignment_history', [
            'order_id' => $fixture['order_id'],
            'previous_location_id' => $fixture['source_location_id'],
            'new_location_id' => $fixture['target_location_id'],
            'inventory_account_id' => $fixture['target_account_id'],
            'manager_employee_id' => $fixture['manager_employee_id'],
            'assignment_method' => 'manager_override',
            'reason' => 'Branch operational issue',
        ]);
        $this->assertDatabaseCount('inventory_transactions', 2);
    }

    public function test_insufficient_destination_inventory_rolls_back_reassignment(): void
    {
        $fixture = $this->createAssignmentFixture(targetOnHand: '1.000000');

        $this->actingAs($fixture['manager'])
            ->putJson("/api/manager/orders/{$fixture['order_id']}/assignment", [
                'inventory_account_id' => $fixture['target_account_id'],
                'reason' => 'Branch operational issue',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('inventory');

        $this->assertDatabaseHas('orders', [
            'id' => $fixture['order_id'],
            'assigned_location_id' => $fixture['source_location_id'],
        ]);
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $fixture['order_id'],
            'location_id' => $fixture['source_location_id'],
            'status' => 'active',
        ]);
        $this->assertDatabaseMissing('inventory_reservations', [
            'order_id' => $fixture['order_id'],
            'location_id' => $fixture['target_location_id'],
            'status' => 'active',
        ]);
        $this->assertDatabaseCount('inventory_transactions', 0);
        $this->assertDatabaseCount('order_assignment_history', 0);
    }

    public function test_manager_reassignment_accepts_only_a_cart_with_an_active_deployment(): void
    {
        $fixture = $this->createAssignmentFixture(targetOnHand: '3.000000', targetCart: true);

        $this->actingAs($fixture['manager'])
            ->putJson("/api/manager/orders/{$fixture['order_id']}/assignment", [
                'inventory_account_id' => $fixture['target_account_id'],
                'reason' => 'Use deployed mobile cart',
            ])
            ->assertOk()
            ->assertJsonPath('assignment.assigned_location_id', $fixture['target_location_id'])
            ->assertJsonPath('assignment.assigned_mobile_cart_id', $fixture['target_cart_id']);
    }

    private function createAssignmentFixture(string $targetOnHand, bool $targetCart = false): array
    {
        $now = now();
        $managerUserId = DB::table('users')->insertGetId([
            'name' => 'Assignment Manager',
            'email' => 'assignment-manager-'.uniqid().'@example.test',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $managerEmployeeId = DB::table('employees')->insertGetId([
            'user_id' => $managerUserId,
            'employee_number' => 'MGR-ASSIGN-'.uniqid(),
            'full_name' => 'Assignment Manager',
            'hired_at' => $now,
            'terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $managerEmployeeId,
            'role_id' => DB::table('roles')->where('name', 'manager')->value('id'),
        ]);

        $sourceLocationId = $this->createLocation('ASSIGN-SOURCE');
        $targetLocationId = $this->createLocation('ASSIGN-TARGET');
        $sourceAccountId = $this->createInventoryAccount($sourceLocationId, null);
        $targetCartId = null;
        if ($targetCart) {
            $targetCartId = DB::table('mobile_carts')->insertGetId([
                'asset_code' => 'CART-'.strtoupper(substr(uniqid(), 0, 8)),
                'status' => 'in_service',
                'status_changed_at' => $now,
                'retired_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $deploymentId = DB::table('cart_deployments')->insertGetId([
                'mobile_cart_id' => $targetCartId,
                'location_id' => $targetLocationId,
                'status' => 'planned',
                'scheduled_start_at' => $now->copy()->subHour(),
                'scheduled_end_at' => $now->copy()->addHour(),
                'started_at' => null,
                'closed_at' => null,
                'cancelled_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('cart_deployments')->where('id', $deploymentId)->update([
                'status' => 'active',
                'started_at' => $now->copy()->subMinutes(30),
                'updated_at' => $now,
            ]);
            $targetAccountId = $this->createInventoryAccount(null, $targetCartId);
        } else {
            $targetAccountId = $this->createInventoryAccount($targetLocationId, null);
        }

        $ingredientId = DB::table('ingredients')->insertGetId([
            'code' => 'ASSIGN-INGREDIENT-'.uniqid(),
            'name' => 'Assignment Ingredient',
            'unit' => 'gram',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach ([
            [$sourceAccountId, '10.000000', '2.000000'],
            [$targetAccountId, $targetOnHand, '0.000000'],
        ] as [$accountId, $onHand, $reserved]) {
            DB::table('inventory_balances')->insert([
                'inventory_account_id' => $accountId,
                'ingredient_id' => $ingredientId,
                'on_hand_quantity' => $onHand,
                'reserved_quantity' => $reserved,
                'updated_at' => $now,
            ]);
        }

        $customerUserId = DB::table('users')->insertGetId([
            'name' => 'Assignment Customer',
            'email' => 'assignment-customer-'.uniqid().'@example.test',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $profileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $customerUserId,
            'full_name' => 'Assignment Customer',
            'mobile_number' => '09170000000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Assignment Barangay '.uniqid(),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $profileId,
            'recipient_full_name' => 'Assignment Customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Assignment address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'ASSIGN-ORDER-'.uniqid(),
            'order_channel' => 'online',
            'customer_profile_id' => $profileId,
            'assigned_location_id' => $sourceLocationId,
            'assigned_mobile_cart_id' => null,
            'customer_address_id' => $addressId,
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
            'subtotal_snapshot' => '100.00',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '20.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '120.00',
            'gcash_deadline_at' => null,
            'submitted_at' => $now,
            'completed_at' => null,
            'cancelled_at' => null,
            'expired_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('inventory_reservations')->insert([
            'order_reference' => 'ASSIGN-ORDER',
            'order_id' => $orderId,
            'location_id' => $sourceLocationId,
            'mobile_cart_id' => null,
            'ingredient_id' => $ingredientId,
            'reserved_quantity' => '2.000000',
            'status' => 'active',
            'reserved_at' => $now,
            'committed_at' => null,
            'released_at' => null,
            'release_reason' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'manager' => User::query()->findOrFail($managerUserId),
            'manager_employee_id' => $managerEmployeeId,
            'order_id' => $orderId,
            'source_location_id' => $sourceLocationId,
            'target_location_id' => $targetLocationId,
            'source_account_id' => $sourceAccountId,
            'target_account_id' => $targetAccountId,
            'target_cart_id' => $targetCartId,
        ];
    }

    private function createLocation(string $code): int
    {
        $now = now();

        return (int) DB::table('locations')->insertGetId([
            'location_code' => $code.'-'.strtoupper(substr(uniqid(), 0, 8)),
            'name' => $code,
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function createInventoryAccount(?int $locationId, ?int $cartId): int
    {
        $now = now();

        return (int) DB::table('inventory_accounts')->insertGetId([
            'location_id' => $locationId,
            'mobile_cart_id' => $cartId,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
