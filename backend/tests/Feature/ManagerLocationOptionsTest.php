<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerLocationOptionsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_location_list_options_skip_unused_data_and_limit_deployments_to_active(): void
    {
        $manager = $this->createManager();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });

        $this->actingAs($manager)
            ->getJson('/api/manager/locations?include_mobile_carts=false&include_deployments=false')
            ->assertOk()
            ->assertJsonPath('mobile_carts', [])
            ->assertJsonPath('deployments', []);

        $locationQueries = array_filter(
            $queries,
            static fn (array $query): bool => str_contains(strtolower($query['sql']), 'mobile_carts')
                || str_contains(strtolower($query['sql']), 'cart_deployments'),
        );
        $this->assertSame([], array_values($locationQueries));

        $queries = [];
        $this->getJson('/api/manager/locations?active_deployments_only=true')
            ->assertOk()
            ->assertJsonPath('deployments', []);

        $deploymentQueries = array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_contains(strtolower($query['sql']), 'cart_deployments'),
        ));
        $this->assertCount(1, $deploymentQueries);
        $this->assertContains('active', $deploymentQueries[0]['bindings']);
    }

    private function createManager(): User
    {
        $suffix = strtolower(bin2hex(random_bytes(5)));
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Location options manager',
            'email' => 'location-options-'.$suffix.'@example.test',
            'password' => Hash::make('temporary-password'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => 'MANAGER-'.strtoupper($suffix),
            'full_name' => 'Location Options Manager',
            'hired_at' => $now,
            'terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => DB::table('roles')->where('name', 'manager')->value('id'),
        ]);

        return User::query()->findOrFail($userId);
    }
}
