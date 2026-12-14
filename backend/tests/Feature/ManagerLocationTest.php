<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerLocationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_manager_creates_inventory_backed_location_and_cart_then_activates_a_deployment(): void
    {
        $manager = $this->createManager();
        $this->actingAs($manager);

        $locationId = (int) $this->postJson('/api/manager/locations', [
            'location_code' => 'manager-location',
            'name' => 'Manager Location',
            'location_type' => 'permanent_branch',
            'latitude' => '7.447000',
            'longitude' => '125.807000',
            'coordinates_confirmed' => true,
        ])->assertCreated()
            ->json('location_id');
        $this->assertDatabaseHas('inventory_accounts', [
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('locations', [
            'id' => $locationId,
            'location_code' => 'MANAGER-LOCATION',
        ]);
        $this->assertNotNull(
            DB::table('locations')
                ->where('id', $locationId)
                ->value('routing_coordinates_confirmed_at'),
        );

        $cartId = (int) $this->postJson('/api/manager/mobile-carts', [
            'asset_code' => 'manager-cart',
            'name' => 'Manager Cart',
            'latitude' => '7.448000',
            'longitude' => '125.808000',
            'coordinates_confirmed' => true,
        ])->assertCreated()
            ->json('mobile_cart_id');
        $this->assertDatabaseHas('inventory_accounts', [
            'location_id' => null,
            'mobile_cart_id' => $cartId,
            'is_active' => true,
        ]);

        $startAt = now()->subMinutes(2)->setTimezone('Asia/Manila')->format('Y-m-d H:i:s');
        $endAt = now()->addHour()->setTimezone('Asia/Manila')->format('Y-m-d H:i:s');
        $deploymentId = (int) $this->postJson('/api/manager/deployments', [
            'mobile_cart_id' => $cartId,
            'location_id' => $locationId,
            'scheduled_start_at' => $startAt,
            'scheduled_end_at' => $endAt,
        ])->assertCreated()
            ->json('deployment_id');

        $this->postJson("/api/manager/deployments/{$deploymentId}/activate")
            ->assertOk()
            ->assertJsonPath('updated', true);
        $this->assertDatabaseHas('cart_deployments', [
            'id' => $deploymentId,
            'status' => 'active',
        ]);

        $this->putJson("/api/manager/mobile-carts/{$cartId}", [
            'status' => 'maintenance',
        ])->assertUnprocessable();
    }

    public function test_non_manager_cannot_create_locations(): void
    {
        $customer = $this->createUser('customer-manager-location@example.test');
        $this->actingAs($customer)
            ->postJson('/api/manager/locations', [
                'location_code' => 'NO-ACCESS',
                'name' => 'No access',
                'location_type' => 'permanent_branch',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('locations', 0);
    }

    private function createManager(): User
    {
        $user = $this->createUser('manager-location@example.test');
        $now = now();
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => 'MGR-LOCATION-TEST',
            'full_name' => 'Location Manager',
            'hired_at' => $now,
            'terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => DB::table('roles')->where('name', 'manager')->value('id'),
        ]);

        return $user;
    }

    private function createUser(string $email): User
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Manager location test',
            'email' => $email,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::query()->findOrFail($userId);
    }
}
