<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\ManagerDeliveryZoneService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerCoverageTest extends TestCase
{
    use DatabaseMigrations;

    public function test_manager_can_manage_zone_and_barangay_coverage(): void
    {
        [$manager] = $this->createEmployee('manager', 'coverage-manager@example.test');
        $barangayId = $this->createBarangay('Coverage Barangay');

        $this->actingAs($manager)
            ->postJson('/api/manager/delivery-zones', [
                'name' => 'North Zone',
                'fixed_delivery_fee' => '65.00',
                'is_active' => true,
                'barangay_ids' => [$barangayId],
            ])
            ->assertCreated()
            ->assertJsonPath('zone.is_active', true);

        $zoneId = (int) DB::table('delivery_zones')->where('name', 'North Zone')->value('id');
        $this->getJson('/api/manager/delivery-zones')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $barangayId,
                'active_delivery_zone_id' => $zoneId,
            ]);
        $this->assertDatabaseHas('active_delivery_zone_barangays', [
            'barangay_id' => $barangayId,
            'delivery_zone_id' => $zoneId,
        ]);
        $orderId = $this->createOrderWithDeliverySnapshot($barangayId, '65.00');

        $this->putJson("/api/manager/delivery-zones/{$zoneId}", [
            'name' => 'North Zone',
            'fixed_delivery_fee' => '80.00',
            'is_active' => false,
            'barangay_ids' => [$barangayId],
        ])
            ->assertOk()
            ->assertJsonPath('zone.fixed_delivery_fee', '80.00');
        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'delivery_fee_snapshot' => '65.00',
        ]);
        $this->assertDatabaseMissing('active_delivery_zone_barangays', [
            'barangay_id' => $barangayId,
        ]);

        $this->putJson("/api/manager/delivery-zones/{$zoneId}", [
            'name' => 'North Zone',
            'fixed_delivery_fee' => '80.00',
            'is_active' => true,
            'barangay_ids' => [$barangayId],
        ])->assertOk();
        $this->assertDatabaseHas('active_delivery_zone_barangays', [
            'barangay_id' => $barangayId,
            'delivery_zone_id' => $zoneId,
        ]);

        $replacementBarangayId = $this->createBarangay('Replacement Coverage Barangay');
        $this->putJson("/api/manager/delivery-zones/{$zoneId}", [
            'name' => 'North Zone',
            'fixed_delivery_fee' => '80.00',
            'is_active' => true,
            'barangay_ids' => [$replacementBarangayId],
        ])->assertOk();
        $this->assertDatabaseMissing('active_delivery_zone_barangays', [
            'barangay_id' => $barangayId,
        ]);
        $this->assertDatabaseHas('active_delivery_zone_barangays', [
            'barangay_id' => $replacementBarangayId,
            'delivery_zone_id' => $zoneId,
        ]);

        $this->postJson('/api/manager/barangays', [
            'name' => 'New Coverage Barangay',
            'code' => 'NCB-01',
            'is_active' => true,
        ])->assertCreated();
        $newBarangayId = (int) DB::table('barangays')
            ->where('code', 'NCB-01')
            ->value('id');
        $this->putJson("/api/manager/barangays/{$newBarangayId}", [
            'name' => 'New Coverage Barangay',
            'code' => 'NCB-01',
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('barangay.is_active', false);
    }

    public function test_overlapping_active_coverage_is_rejected_but_inactive_zone_may_be_prepared(): void
    {
        [$manager] = $this->createEmployee('manager', 'coverage-overlap-manager@example.test');
        $barangayId = $this->createBarangay('Overlap Barangay');

        $this->actingAs($manager)
            ->postJson('/api/manager/delivery-zones', [
                'name' => 'Active Zone',
                'fixed_delivery_fee' => '50.00',
                'is_active' => true,
                'barangay_ids' => [$barangayId],
            ])
            ->assertCreated();

        $this->postJson('/api/manager/delivery-zones', [
            'name' => 'Draft Zone',
            'fixed_delivery_fee' => '60.00',
            'is_active' => false,
            'barangay_ids' => [$barangayId],
        ])->assertCreated();
        $draftId = (int) DB::table('delivery_zones')->where('name', 'Draft Zone')->value('id');

        $this->putJson("/api/manager/delivery-zones/{$draftId}", [
            'name' => 'Draft Zone',
            'fixed_delivery_fee' => '60.00',
            'is_active' => true,
            'barangay_ids' => [$barangayId],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('barangay_ids');
        $this->assertDatabaseHas('delivery_zones', [
            'id' => $draftId,
            'is_active' => false,
        ]);
        $this->assertSame(
            1,
            DB::table('active_delivery_zone_barangays')
                ->where('barangay_id', $barangayId)
                ->count(),
        );
    }

    public function test_only_an_active_manager_can_change_delivery_coverage(): void
    {
        [$cashier] = $this->createEmployee('cashier', 'coverage-cashier@example.test');

        $this->actingAs($cashier)
            ->postJson('/api/manager/barangays', [
                'name' => 'Unauthorized Barangay',
                'is_active' => true,
            ])
            ->assertForbidden();
    }

    public function test_independent_transactions_cannot_activate_overlapping_coverage(): void
    {
        [$managerUser, $managerId] = $this->createEmployee('manager', 'coverage-concurrency@example.test');
        $manager = Employee::query()->findOrFail($managerId);
        $barangayId = $this->createBarangay('Concurrent Coverage Barangay');
        $service = app(ManagerDeliveryZoneService::class);
        $firstZone = $service->saveZone([
            'name' => 'First Concurrent Zone',
            'fixed_delivery_fee' => '50.00',
            'is_active' => false,
            'barangay_ids' => [$barangayId],
        ], $manager);
        $secondZone = $service->saveZone([
            'name' => 'Second Concurrent Zone',
            'fixed_delivery_fee' => '75.00',
            'is_active' => false,
            'barangay_ids' => [$barangayId],
        ], $manager);

        config([
            'database.connections.coverage_concurrency' => config('database.connections.pgsql'),
        ]);
        DB::purge('coverage_concurrency');
        $first = DB::connection('pgsql');
        $second = DB::connection('coverage_concurrency');

        try {
            $first->beginTransaction();
            $second->beginTransaction();
            $second->statement("SET LOCAL lock_timeout = '150ms'");
            $service->saveZone([
                'name' => 'First Concurrent Zone',
                'fixed_delivery_fee' => '50.00',
                'is_active' => true,
                'barangay_ids' => [$barangayId],
            ], $manager, (int) $firstZone['id']);
            DB::setDefaultConnection('coverage_concurrency');

            try {
                $service->saveZone([
                    'name' => 'Second Concurrent Zone',
                    'fixed_delivery_fee' => '75.00',
                    'is_active' => true,
                    'barangay_ids' => [$barangayId],
                ], $manager, (int) $secondZone['id']);
                $this->fail('A concurrent overlapping zone unexpectedly activated.');
            } catch (QueryException $exception) {
                $this->assertSame(
                    '55P03',
                    (string) ($exception->errorInfo[0] ?? $exception->getCode()),
                );
            } finally {
                $second->rollBack();
            }

            $first->commit();
            DB::setDefaultConnection('coverage_concurrency');

            try {
                $service->saveZone([
                    'name' => 'Second Concurrent Zone',
                    'fixed_delivery_fee' => '75.00',
                    'is_active' => true,
                    'barangay_ids' => [$barangayId],
                ], $manager, (int) $secondZone['id']);
                $this->fail('The committed active zone did not prevent overlapping coverage.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('barangay_ids', $exception->errors());
            }

            $this->assertSame(
                (int) $firstZone['id'],
                (int) $first->table('active_delivery_zone_barangays')
                    ->where('barangay_id', $barangayId)
                    ->value('delivery_zone_id'),
            );
        } finally {
            DB::setDefaultConnection('pgsql');
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
            if ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
            DB::purge('coverage_concurrency');
        }
    }

    private function createBarangay(string $name): int
    {
        return (int) DB::table('barangays')->insertGetId([
            'name' => $name,
            'code' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createOrderWithDeliverySnapshot(int $barangayId, string $fee): int
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Coverage customer',
            'email' => 'coverage-customer-'.uniqid().'@example.test',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $profileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $userId,
            'full_name' => 'Coverage customer',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'COVERAGE-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Coverage location',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $profileId,
            'recipient_full_name' => 'Coverage customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Coverage snapshot address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) DB::table('orders')->insertGetId([
            'order_number' => 'COVERAGE-'.strtoupper(bin2hex(random_bytes(5))),
            'customer_profile_id' => $profileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
            'subtotal_snapshot' => '100.00',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => $fee,
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '165.00',
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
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
            'employee_number' => strtoupper($roleName).'-COVERAGE',
            'full_name' => ucfirst($roleName).' coverage staff',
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
