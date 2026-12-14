<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class StaffAdministrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']);
    }

    public function test_manager_can_create_manager_and_cashier_accounts_with_immutable_role_history(): void
    {
        [$manager, $managerId] = $this->createEmployee('manager');
        $managerPayload = $this->staffPayload('manager');

        $this->actingAs($manager)
            ->postJson('/api/manager/staff', $managerPayload)
            ->assertCreated()
            ->assertJsonPath('must_change_password', true);

        $cashierPayload = $this->staffPayload('cashier');
        $this->postJson('/api/manager/staff', $cashierPayload)
            ->assertCreated()
            ->assertJsonPath('must_change_password', true);

        $created = DB::table('employees')
            ->where('user_id', DB::table('users')->where('email', $cashierPayload['email'])->value('id'))
            ->first();
        $this->assertNotNull($created);
        $this->assertDatabaseHas('employee_roles', [
            'employee_id' => DB::table('employees')
                ->where('user_id', DB::table('users')->where('email', $managerPayload['email'])->value('id'))
                ->value('id'),
            'role_id' => DB::table('roles')->where('name', 'manager')->value('id'),
        ]);
        $this->assertDatabaseHas('employee_role_history', [
            'employee_id' => $created->id,
            'previous_role_id' => null,
            'actor_employee_id' => $managerId,
        ]);
        $this->assertDatabaseHas('employees', [
            'id' => $created->id,
            'must_change_password' => true,
        ]);

        $forbiddenPayload = $this->staffPayload('cashier');
        $forbiddenPayload['permissions'] = ['system.admin'];
        $this->postJson('/api/manager/staff', $forbiddenPayload)->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['email' => $forbiddenPayload['email']]);
    }

    public function test_non_managers_cannot_create_staff_and_role_changes_and_deactivation_revoke_access(): void
    {
        [$manager] = $this->createEmployee('manager');
        [$cashier, $cashierId] = $this->createEmployee('cashier');
        [, $otherCashierId] = $this->createEmployee('cashier');
        $locationId = $this->createLocation();

        $this->actingAs($cashier)
            ->postJson('/api/manager/staff', $this->staffPayload('cashier'))
            ->assertForbidden();

        $this->actingAs($manager)
            ->putJson("/api/manager/staff/{$cashierId}/role", ['role' => 'manager'])
            ->assertOk()
            ->assertJsonPath('updated', true);
        $this->assertDatabaseHas('employee_role_history', [
            'employee_id' => $cashierId,
            'actor_employee_id' => $manager->employee->id,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $cashier->id,
            'session_version' => 2,
        ]);
        $this->actingAs($cashier)
            ->withHeader('Origin', 'http://localhost:5173')
            ->withSession([
                'account_session_version' => 1,
                'account_session_activity_at' => now()->timestamp,
            ])
            ->getJson('/api/cashier/preparation-orders')
            ->assertUnauthorized();

        $this->actingAs($manager)
            ->postJson("/api/manager/staff/{$otherCashierId}/locations", [
                'location_id' => $locationId,
            ])->assertCreated();
        $this->actingAs($manager)
            ->postJson("/api/manager/staff/{$otherCashierId}/deactivate")
            ->assertOk();
        $this->assertDatabaseHas('employees', [
            'id' => $otherCashierId,
            'terminated_by_employee_id' => $manager->employee->id,
        ]);
        $this->assertDatabaseHas('employee_location_assignments', [
            'employee_id' => $otherCashierId,
            'location_id' => $locationId,
            'revoked_by_employee_id' => $manager->employee->id,
        ]);
        $this->assertDatabaseHas('employee_deactivation_history', [
            'employee_id' => $otherCashierId,
            'actor_employee_id' => $manager->employee->id,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => DB::table('employees')->where('id', $otherCashierId)->value('user_id'),
            'session_version' => 2,
        ]);
    }

    public function test_temporary_password_must_be_changed_before_other_protected_operations(): void
    {
        [$employee, $employeeId] = $this->createEmployee('cashier');
        DB::table('employees')->where('id', $employeeId)->update(['must_change_password' => true]);

        $this->actingAs($employee)
            ->withHeader('Origin', 'http://localhost:5173')
            ->getJson('/api/cashier/preparation-orders')
            ->assertStatus(423)
            ->assertJsonPath('code', 'password_change_required');

        $this->putJson('/api/account/password', [
            'current_password' => 'temporary-password',
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertOk()
            ->assertJsonPath('password_changed', true)
            ->assertJsonPath('logged_out', true);

        $this->assertDatabaseHas('employees', [
            'id' => $employeeId,
            'must_change_password' => false,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'session_version' => 2,
        ]);
        $this->assertTrue(Hash::check('new-secure-password', $employee->fresh()->password));
    }

    public function test_customer_and_employee_idle_timeouts_are_enforced(): void
    {
        $customer = $this->createCustomer();
        $employee = $this->createEmployee('cashier')[0];

        $this->actingAs($customer)
            ->withHeader('Origin', 'http://localhost:5173')
            ->withSession([
                'account_session_version' => 1,
                'account_session_activity_at' => now()->subDays(30)->timestamp,
            ])
            ->getJson('/api/cart')
            ->assertUnauthorized();

        $this->actingAs($employee)
            ->withHeader('Origin', 'http://localhost:5173')
            ->withSession([
                'account_session_version' => 1,
                'account_session_activity_at' => now()->subHours(8)->timestamp,
            ])
            ->getJson('/api/cashier/preparation-orders')
            ->assertUnauthorized();
    }

    public function test_cashiers_can_only_prepare_orders_at_assigned_locations(): void
    {
        $manager = $this->createEmployee('manager')[0];
        $customer = $this->createCustomer();
        $assignedLocation = $this->createLocation();
        $otherLocation = $this->createLocation();
        [$cashier, $cashierEmployeeId] = $this->createEmployee('cashier');
        $this->assignLocation($cashierEmployeeId, (int) $assignedLocation, (int) $manager->employee->id);
        $assignedOrderId = $this->createOrder($customer, $assignedLocation, 'confirmed');
        $otherOrderId = $this->createOrder($customer, $otherLocation, 'confirmed');

        $this->actingAs($cashier)
            ->getJson('/api/cashier/preparation-orders')
            ->assertOk()
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.id', $assignedOrderId);

        $this->patchJson("/api/orders/{$assignedOrderId}/status", ['status' => 'preparing'])
            ->assertOk()
            ->assertJsonPath('order.order_status', 'preparing');
        $this->patchJson("/api/orders/{$assignedOrderId}/status", ['status' => 'ready'])
            ->assertOk()
            ->assertJsonPath('order.order_status', 'ready');
        $this->patchJson("/api/orders/{$otherOrderId}/status", ['status' => 'preparing'])
            ->assertForbidden();
        $this->assertDatabaseHas('orders', ['id' => $assignedOrderId, 'status' => 'preparing']);
    }

    private function createEmployee(string $roleName): array
    {
        $now = now();
        $email = $roleName.'-'.strtolower(bin2hex(random_bytes(5))).'@example.test';
        $userId = DB::table('users')->insertGetId([
            'name' => ucfirst($roleName),
            'email' => $email,
            'password' => Hash::make('temporary-password'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => strtoupper($roleName).'-'.strtoupper(bin2hex(random_bytes(4))),
            'full_name' => ucfirst($roleName).' Staff',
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

    private function createCustomer(): User
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Staff test customer',
            'email' => 'customer-'.strtolower(bin2hex(random_bytes(5))).'@example.test',
            'password' => Hash::make('customer-password'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('customer_profiles')->insert([
            'user_id' => $userId,
            'full_name' => 'Staff test customer',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::query()->findOrFail($userId);
    }

    private function createLocation(): int
    {
        return (int) DB::table('locations')->insertGetId([
            'location_code' => 'STAFF-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Staff test location',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assignLocation(int $employeeId, int $locationId, int $managerId): void
    {
        DB::table('employee_location_assignments')->insert([
            'employee_id' => $employeeId,
            'location_id' => $locationId,
            'assigned_at' => now(),
            'assigned_by_employee_id' => $managerId,
        ]);
    }

    private function createOrder(User $customer, int $locationId, string $status): int
    {
        $now = now();
        $profileId = (int) $customer->customerProfile->id;
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Staff test barangay '.strtolower(bin2hex(random_bytes(4))),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $profileId,
            'recipient_full_name' => 'Staff test customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Test address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'is_default' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) DB::table('orders')->insertGetId([
            'order_number' => 'STAFF-ORDER-'.strtoupper(bin2hex(random_bytes(4))),
            'customer_profile_id' => $profileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => $status,
            'payment_status' => 'unpaid',
            'subtotal_snapshot' => '100.00',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '0.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '100.00',
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function staffPayload(string $role): array
    {
        return [
            'full_name' => 'New '.$role,
            'employee_number' => 'STAFF-'.strtoupper(bin2hex(random_bytes(5))),
            'mobile_number' => '09170000000',
            'email' => $role.'-'.strtolower(bin2hex(random_bytes(5))).'@example.test',
            'role' => $role,
            'password' => 'temporary-password',
            'password_confirmation' => 'temporary-password',
        ];
    }
}
