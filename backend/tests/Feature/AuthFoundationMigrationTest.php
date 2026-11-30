<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CustomerProfile;
use App\Models\Employee;
use App\Models\EmployeeLocationAssignment;
use App\Models\Role;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class AuthFoundationMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const TIMESTAMP = '2026-11-30 04:00:00+00:00';

    public function test_auth_tables_use_bigint_ids_and_timestamptz_columns(): void
    {
        $columns = DB::select(
            <<<'SQL'
            SELECT table_name, column_name, data_type
            FROM information_schema.columns
            WHERE table_schema = 'public'
              AND table_name IN (
                  'customer_profiles',
                  'employees',
                  'roles',
                  'permissions',
                  'employee_location_assignments'
              )
              AND column_name IN ('id', 'created_at', 'updated_at', 'hired_at', 'assigned_at')
            SQL
        );

        $types = collect($columns)
            ->mapWithKeys(fn (object $column): array => [
                $column->table_name.'.'.$column->column_name => $column->data_type,
            ]);

        foreach ([
            'customer_profiles.id',
            'employees.id',
            'roles.id',
            'permissions.id',
            'employee_location_assignments.id',
        ] as $column) {
            $this->assertSame('bigint', $types->get($column));
        }

        foreach ([
            'customer_profiles.created_at',
            'customer_profiles.updated_at',
            'employees.hired_at',
            'employees.created_at',
            'employees.updated_at',
            'employee_location_assignments.assigned_at',
        ] as $column) {
            $this->assertSame('timestamp with time zone', $types->get($column));
        }
    }

    public function test_customer_and_employee_profiles_are_one_to_one_with_users(): void
    {
        $customerUserId = $this->createUser('customer@example.com');
        $employeeUserId = $this->createUser('cashier@example.com');

        $customerProfileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $customerUserId,
            'full_name' => 'Customer One',
            'mobile_number' => '09170000000',
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $employeeUserId,
            'employee_number' => 'EMP-001',
            'full_name' => 'Cashier One',
            'mobile_number' => '09170000001',
            'hired_at' => self::TIMESTAMP,
            'terminated_at' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $customer = CustomerProfile::findOrFail($customerProfileId);
        $employee = Employee::findOrFail($employeeId);

        $this->assertSame($customerUserId, $customer->user->getKey());
        $this->assertSame($employeeUserId, $employee->user->getKey());

        $this->expectException(QueryException::class);
        DB::table('customer_profiles')->insert([
            'user_id' => $customerUserId,
            'full_name' => 'Duplicate Customer',
            'mobile_number' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_employee_roles_and_location_assignments_are_connected(): void
    {
        $employeeUserId = $this->createUser('manager@example.com');
        $employeeId = $this->createEmployee($employeeUserId, 'EMP-002');
        $locationId = $this->createLocation();
        $managerRole = Role::where('name', 'manager')->firstOrFail();

        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => $managerRole->getKey(),
        ]);

        $assignmentId = DB::table('employee_location_assignments')->insertGetId([
            'employee_id' => $employeeId,
            'location_id' => $locationId,
            'assigned_at' => self::TIMESTAMP,
            'revoked_at' => null,
            'assigned_by_employee_id' => $employeeId,
        ]);

        $employee = Employee::findOrFail($employeeId);

        $this->assertTrue($employee->hasRole('manager'));
        $this->assertTrue($employee->isAssignedToLocation($locationId));
        $this->assertTrue($employee->locations()->whereKey($locationId)->exists());
        $this->assertSame($locationId, EmployeeLocationAssignment::findOrFail($assignmentId)->location->getKey());

        $this->expectException(QueryException::class);
        DB::table('employee_location_assignments')->insert([
            'employee_id' => $employeeId,
            'location_id' => $locationId,
            'assigned_at' => '2026-11-30 05:00:00+00:00',
            'revoked_at' => null,
            'assigned_by_employee_id' => $employeeId,
        ]);
    }

    public function test_invalid_foreign_references_are_rejected(): void
    {
        $this->expectException(QueryException::class);
        DB::table('employee_location_assignments')->insert([
            'employee_id' => 9223372036854775807,
            'location_id' => 9223372036854775807,
            'assigned_at' => self::TIMESTAMP,
            'revoked_at' => null,
            'assigned_by_employee_id' => 9223372036854775807,
        ]);
    }

    public function test_duplicate_role_permission_and_employee_role_assignments_are_rejected(): void
    {
        $managerRole = Role::where('name', 'manager')->firstOrFail();
        $permissionId = DB::table('permissions')->insertGetId([
            'name' => 'gcash.approve',
            'description' => 'Approve manual GCash payments.',
            'created_at' => self::TIMESTAMP,
        ]);

        DB::table('role_permissions')->insert([
            'role_id' => $managerRole->getKey(),
            'permission_id' => $permissionId,
        ]);

        $this->expectException(QueryException::class);
        DB::table('role_permissions')->insert([
            'role_id' => $managerRole->getKey(),
            'permission_id' => $permissionId,
        ]);
    }

    public function test_duplicate_employee_role_assignment_is_rejected(): void
    {
        $employeeUserId = $this->createUser('role-assigned@example.com');
        $employeeId = $this->createEmployee($employeeUserId, 'EMP-004');
        $managerRole = Role::where('name', 'manager')->firstOrFail();

        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => $managerRole->getKey(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => $managerRole->getKey(),
        ]);
    }

    public function test_profile_and_employee_user_deletion_is_restricted(): void
    {
        $customerUserId = $this->createUser('delete-customer@example.com');
        DB::table('customer_profiles')->insert([
            'user_id' => $customerUserId,
            'full_name' => 'Customer',
            'mobile_number' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->expectException(QueryException::class);
        DB::table('users')->where('id', $customerUserId)->delete();
    }

    public function test_location_and_employee_deletion_is_restricted_by_assignments(): void
    {
        $employeeUserId = $this->createUser('assigned@example.com');
        $employeeId = $this->createEmployee($employeeUserId, 'EMP-003');
        $locationId = $this->createLocation();

        DB::table('employee_location_assignments')->insert([
            'employee_id' => $employeeId,
            'location_id' => $locationId,
            'assigned_at' => self::TIMESTAMP,
            'revoked_at' => null,
            'assigned_by_employee_id' => $employeeId,
        ]);

        $this->expectException(QueryException::class);
        DB::table('locations')->where('id', $locationId)->delete();
    }

    private function createUser(string $email): int
    {
        return (int) DB::table('users')->insertGetId([
            'name' => $email,
            'email' => $email,
            'email_verified_at' => null,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'remember_token' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createEmployee(int $userId, string $employeeNumber): int
    {
        return (int) DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => $employeeNumber,
            'full_name' => 'Employee',
            'mobile_number' => null,
            'hired_at' => self::TIMESTAMP,
            'terminated_at' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createLocation(): int
    {
        $locationCode = 'BRANCH-'.random_int(1000, 9999);

        return (int) DB::table('locations')->insertGetId([
            'location_code' => $locationCode,
            'name' => 'Test Branch',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }
}
