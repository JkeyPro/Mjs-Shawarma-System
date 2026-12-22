<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\CustomerAddress;
use App\Models\CustomerProfile;
use App\Models\DeliveryZone;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class DeliveryCoverageMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const TIMESTAMP = '2026-11-30 06:00:00+00:00';

    public function test_delivery_tables_use_bigint_numeric_and_timestamptz_types(): void
    {
        $columns = DB::select(
            <<<'SQL'
            SELECT table_name, column_name, data_type, numeric_precision, numeric_scale
            FROM information_schema.columns
            WHERE table_schema = 'public'
              AND table_name IN (
                  'barangays',
                  'delivery_zones',
                  'delivery_zone_barangays',
                  'customer_addresses'
              )
              AND column_name IN (
                  'id',
                  'fixed_delivery_fee',
                  'created_at',
                  'updated_at',
                  'assigned_at'
              )
            SQL
        );

        $types = collect($columns)->mapWithKeys(
            fn (object $column): array => [
                $column->table_name.'.'.$column->column_name => [
                    'type' => $column->data_type,
                    'precision' => $column->numeric_precision,
                    'scale' => $column->numeric_scale,
                ],
            ]
        );

        foreach ([
            'barangays.id',
            'delivery_zones.id',
            'customer_addresses.id',
        ] as $column) {
            $this->assertSame('bigint', $types->get($column)['type']);
        }

        $this->assertSame('numeric', $types->get('delivery_zones.fixed_delivery_fee')['type']);
        $this->assertSame(12, $types->get('delivery_zones.fixed_delivery_fee')['precision']);
        $this->assertSame(2, $types->get('delivery_zones.fixed_delivery_fee')['scale']);

        foreach ([
            'barangays.created_at',
            'delivery_zones.created_at',
            'customer_addresses.created_at',
        ] as $column) {
            $this->assertSame('timestamp with time zone', $types->get($column)['type']);
        }
    }

    public function test_barangay_names_and_codes_are_controlled_and_unique(): void
    {
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Poblacion',
            'code' => 'POBLACION-001',
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->assertInstanceOf(Barangay::class, Barangay::findOrFail($barangayId));

        $this->expectException(QueryException::class);
        DB::table('barangays')->insert([
            'name' => '  poblacion ',
            'code' => 'POBLACION-002',
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_delivery_zones_require_authorized_managers_and_valid_fees(): void
    {
        $managerId = $this->createEmployeeWithRole('manager', 'EMP-MGR-001');
        $cashierId = $this->createEmployeeWithRole('cashier', 'EMP-CSH-001');

        $zoneId = DB::table('delivery_zones')->insertGetId([
            'name' => 'Central Zone',
            'fixed_delivery_fee' => '75.00',
            'is_active' => true,
            'created_by_employee_id' => $managerId,
            'updated_by_employee_id' => $managerId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $zone = DeliveryZone::findOrFail($zoneId);
        $this->assertSame('75.00', $zone->fixed_delivery_fee);

        $this->expectException(QueryException::class);
        DB::table('delivery_zones')->insert([
            'name' => 'Unauthorized Zone',
            'fixed_delivery_fee' => '50.00',
            'is_active' => true,
            'created_by_employee_id' => $cashierId,
            'updated_by_employee_id' => $cashierId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_negative_delivery_fee_is_rejected(): void
    {
        $managerId = $this->createEmployeeWithRole('manager', 'EMP-MGR-002');

        $this->expectException(QueryException::class);
        DB::table('delivery_zones')->insert([
            'name' => 'Invalid Fee Zone',
            'fixed_delivery_fee' => '-1.00',
            'is_active' => true,
            'created_by_employee_id' => $managerId,
            'updated_by_employee_id' => $managerId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_zone_barangay_assignment_requires_manager_and_rejects_duplicates(): void
    {
        $managerId = $this->createEmployeeWithRole('manager', 'EMP-MGR-003');
        $cashierId = $this->createEmployeeWithRole('cashier', 'EMP-CSH-002');
        $barangayId = $this->createBarangay('San Isidro');
        $zoneId = $this->createZone($managerId, 'South Zone');

        DB::table('delivery_zone_barangays')->insert([
            'delivery_zone_id' => $zoneId,
            'barangay_id' => $barangayId,
            'assigned_by_employee_id' => $managerId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        try {
            DB::table('delivery_zone_barangays')->insert([
                'delivery_zone_id' => $zoneId,
                'barangay_id' => $barangayId,
                'assigned_by_employee_id' => $managerId,
                'created_at' => self::TIMESTAMP,
                'updated_at' => self::TIMESTAMP,
            ]);
            $this->fail('Duplicate zone/barangay assignment was accepted.');
        } catch (QueryException) {
            // Expected.
        }

        $this->expectException(QueryException::class);
        DB::table('delivery_zone_barangays')->insert([
            'delivery_zone_id' => $zoneId,
            'barangay_id' => $this->createBarangay('Rizal'),
            'assigned_by_employee_id' => $cashierId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_customer_addresses_support_multiple_addresses_and_default_uniqueness(): void
    {
        $customerProfileId = $this->createCustomerProfile();
        $barangayId = $this->createBarangay('Centro');

        $firstAddressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $customerProfileId,
            'label' => 'Home',
            'recipient_full_name' => 'Juan Dela Cruz',
            'recipient_mobile_number' => '09170000000',
            'full_address' => '123 Test Street',
            'barangay_id' => $barangayId,
            'landmark' => 'Near the plaza',
            'delivery_instructions' => 'Call before arrival',
            'is_default' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        DB::table('customer_addresses')->insert([
            'customer_profile_id' => $customerProfileId,
            'label' => 'Work',
            'recipient_full_name' => 'Juan Dela Cruz',
            'recipient_mobile_number' => '09170000001',
            'full_address' => '456 Work Street',
            'barangay_id' => $barangayId,
            'landmark' => null,
            'delivery_instructions' => null,
            'is_default' => false,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $address = CustomerAddress::findOrFail($firstAddressId);
        $profile = CustomerProfile::findOrFail($customerProfileId);

        $this->assertSame($barangayId, $address->barangay->getKey());
        $this->assertSame($customerProfileId, $address->customerProfile->getKey());
        $this->assertSame(2, $profile->addresses()->count());

        $this->expectException(QueryException::class);
        DB::table('customer_addresses')->insert([
            'customer_profile_id' => $customerProfileId,
            'label' => 'Duplicate Default',
            'recipient_full_name' => 'Juan Dela Cruz',
            'recipient_mobile_number' => '09170000002',
            'full_address' => '789 Test Street',
            'barangay_id' => $barangayId,
            'landmark' => null,
            'delivery_instructions' => null,
            'is_default' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_address_required_fields_cannot_be_blank(): void
    {
        $customerProfileId = $this->createCustomerProfile();
        $barangayId = $this->createBarangay('Required Fields');

        $this->expectException(QueryException::class);
        DB::table('customer_addresses')->insert([
            'customer_profile_id' => $customerProfileId,
            'label' => null,
            'recipient_full_name' => ' ',
            'recipient_mobile_number' => '09170000000',
            'full_address' => '123 Street',
            'barangay_id' => $barangayId,
            'landmark' => null,
            'delivery_instructions' => null,
            'is_default' => false,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_invalid_delivery_foreign_references_are_rejected(): void
    {
        $this->expectException(QueryException::class);
        DB::table('customer_addresses')->insert([
            'customer_profile_id' => 9223372036854775807,
            'label' => null,
            'recipient_full_name' => 'Juan Dela Cruz',
            'recipient_mobile_number' => '09170000000',
            'full_address' => '123 Street',
            'barangay_id' => 9223372036854775807,
            'landmark' => null,
            'delivery_instructions' => null,
            'is_default' => false,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_zone_and_barangay_deletion_is_restricted_by_assignments(): void
    {
        $managerId = $this->createEmployeeWithRole('manager', 'EMP-MGR-004');
        $barangayId = $this->createBarangay('Deletion Test');
        $zoneId = $this->createZone($managerId, 'Deletion Zone');

        DB::table('delivery_zone_barangays')->insert([
            'delivery_zone_id' => $zoneId,
            'barangay_id' => $barangayId,
            'assigned_by_employee_id' => $managerId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->expectException(QueryException::class);
        DB::table('delivery_zones')->where('id', $zoneId)->delete();
    }

    private function createEmployeeWithRole(string $roleName, string $employeeNumber): int
    {
        $userId = DB::table('users')->insertGetId([
            'name' => $employeeNumber,
            'email' => strtolower($employeeNumber).'@example.com',
            'email_verified_at' => null,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'remember_token' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => $employeeNumber,
            'full_name' => $roleName.' Employee',
            'mobile_number' => null,
            'hired_at' => self::TIMESTAMP,
            'terminated_at' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $roleId = DB::table('roles')->where('name', $roleName)->value('id');

        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => $roleId,
        ]);

        return $employeeId;
    }

    private function createCustomerProfile(): int
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Customer',
            'email' => 'customer-'.uniqid().'@example.com',
            'email_verified_at' => null,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'remember_token' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        return (int) DB::table('customer_profiles')->insertGetId([
            'user_id' => $userId,
            'full_name' => 'Customer',
            'mobile_number' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createBarangay(string $name): int
    {
        if ($name === 'San Isidro') {
            return (int) DB::table('barangays')
                ->where('code', '1102319019')
                ->value('id');
        }

        return (int) DB::table('barangays')->insertGetId([
            'name' => $name,
            'code' => null,
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createZone(int $managerId, string $name): int
    {
        return (int) DB::table('delivery_zones')->insertGetId([
            'name' => $name,
            'fixed_delivery_fee' => '60.00',
            'is_active' => true,
            'created_by_employee_id' => $managerId,
            'updated_by_employee_id' => $managerId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }
}
