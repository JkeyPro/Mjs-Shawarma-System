<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EmployeeRoleHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerStaffListingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']);
    }

    public function test_manager_staff_listing_loads_role_history_from_the_existing_table(): void
    {
        $this->assertSame('employee_role_history', (new EmployeeRoleHistory())->getTable());

        [$manager] = $this->createEmployee('manager');
        [, $staffEmployeeId] = $this->createEmployee('cashier');
        $managerEmployeeId = (int) $manager->employee->id;
        $cashierRoleId = (int) DB::table('roles')->where('name', 'cashier')->value('id');

        DB::table('employee_role_history')->insert([
            'employee_id' => $staffEmployeeId,
            'previous_role_id' => null,
            'new_role_id' => $cashierRoleId,
            'actor_employee_id' => $managerEmployeeId,
            'occurred_at' => now(),
        ]);

        $response = $this->actingAs($manager)
            ->getJson('/api/manager/staff')
            ->assertOk();

        $listedEmployee = collect($response->json('employees'))
            ->firstWhere('id', $staffEmployeeId);

        $this->assertNotNull($listedEmployee);
        $this->assertSame('cashier', $listedEmployee['role_history'][0]['new_role']['name']);
        $this->assertSame('Manager Test', $listedEmployee['role_history'][0]['actor']['full_name']);
    }

    private function createEmployee(string $roleName): array
    {
        $now = now();
        $suffix = strtolower(bin2hex(random_bytes(5)));
        $userId = DB::table('users')->insertGetId([
            'name' => ucfirst($roleName).' Test',
            'email' => $roleName.'-'.$suffix.'@example.test',
            'password' => Hash::make('temporary-password'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => strtoupper($roleName).'-'.strtoupper(bin2hex(random_bytes(4))),
            'full_name' => ucfirst($roleName).' Test',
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
