<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerStaffInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_terminated_manager_cannot_access_manager_operations(): void
    {
        [$manager, $managerId] = $this->createEmployee(
            'manager',
            'terminated-manager-staff-inventory@example.test',
        );
        DB::table('employees')->where('id', $managerId)->update([
            'terminated_at' => now(),
        ]);

        $this->actingAs($manager)
            ->getJson('/api/manager/orders')
            ->assertUnauthorized();
    }

    public function test_manager_can_manage_staff_location_assignments_and_view_inventory_and_coverage(): void
    {
        [$manager, $managerId] = $this->createEmployee('manager', 'manager-staff-inventory@example.test');
        [, $cashierId] = $this->createEmployee('cashier', 'cashier-staff-inventory@example.test');
        $now = now();
        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'STAFF-INV-LOCATION',
            'name' => 'Staff Inventory Location',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $accountId = DB::table('inventory_accounts')->insertGetId([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $ingredientId = DB::table('ingredients')->insertGetId([
            'code' => 'STAFF-INV-INGREDIENT',
            'name' => 'Test Ingredient',
            'unit' => 'gram',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('inventory_balances')->insert([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '8.000000',
            'reserved_quantity' => '3.000000',
            'updated_at' => $now,
        ]);

        $this->actingAs($manager)
            ->postJson("/api/manager/staff/{$cashierId}/locations", [
                'location_id' => $locationId,
            ])
            ->assertCreated();
        $this->assertDatabaseHas('employee_location_assignments', [
            'employee_id' => $cashierId,
            'location_id' => $locationId,
            'assigned_by_employee_id' => $managerId,
            'revoked_at' => null,
        ]);

        $this->getJson('/api/manager/inventory')
            ->assertOk()
            ->assertJsonPath('balances.0.inventory_account_id', $accountId)
            ->assertJsonPath('balances.0.available_quantity', '5.000000');
        $this->getJson('/api/manager/delivery-zones')
            ->assertOk()
            ->assertJsonPath('zones', [])
            ->assertJsonFragment([
                'name' => 'Apokon',
                'code' => '1102319001',
            ]);

        $this->deleteJson("/api/manager/staff/{$cashierId}/locations/{$locationId}")
            ->assertOk()
            ->assertJsonPath('revoked_by_employee_id', $managerId);
        $this->assertDatabaseMissing('employee_location_assignments', [
            'employee_id' => $cashierId,
            'location_id' => $locationId,
            'revoked_at' => null,
        ]);
    }

    private function createEmployee(string $roleName, string $email): array
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => ucfirst($roleName),
            'email' => $email,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => strtoupper($roleName).'-STAFF-INV',
            'full_name' => ucfirst($roleName).' staff',
            'hired_at' => $now,
            'terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => DB::table('roles')->where('name', $roleName)->value('id'),
        ]);

        return [User::query()->findOrFail($userId), $employeeId];
    }
}
