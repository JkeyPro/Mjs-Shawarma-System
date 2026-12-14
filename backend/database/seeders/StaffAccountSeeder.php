<?php

namespace Database\Seeders;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Creates the default manager and cashier accounts for a fresh local database.
 *
 * Accounts live in the database, not in git, so every new clone needs this.
 * Safe to run more than once: existing accounts are left untouched.
 */
class StaffAccountSeeder extends Seeder
{
    private const ACCOUNTS = [
        [
            'role' => 'manager',
            'employee_number' => 'MGR-001',
            'full_name' => 'Default Manager',
            'email' => 'manager@mjshawarma.local',
            'password' => 'Manager@12345',
        ],
        [
            'role' => 'cashier',
            'employee_number' => 'CSH-001',
            'full_name' => 'Default Cashier',
            'email' => 'cashier@mjshawarma.local',
            'password' => 'Cashier@12345',
        ],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Default staff accounts must not be seeded in production.');
        }

        DB::transaction(function (): void {
            $managerId = null;

            foreach (self::ACCOUNTS as $account) {
                $employeeId = $this->ensureAccount($account, $managerId);

                if ($account['role'] === 'manager') {
                    $managerId = $employeeId;
                }
            }
        });
    }

    private function ensureAccount(array $account, ?int $actorId): int
    {
        $existing = User::query()->where('email', $account['email'])->first();
        if ($existing) {
            $this->command?->info("{$account['email']} already exists, skipped.");

            return (int) $existing->employee()->value('id');
        }

        $roleId = DB::table('roles')
            ->where('name', $account['role'])
            ->where('is_system_role', true)
            ->value('id');
        if (! $roleId) {
            throw new RuntimeException("Role {$account['role']} is missing. Run the migrations first.");
        }

        $now = now();
        $user = User::query()->create([
            'name' => $account['full_name'],
            'email' => $account['email'],
            'password' => $account['password'],
        ]);
        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'employee_number' => $account['employee_number'],
            'full_name' => $account['full_name'],
            'hired_at' => $now,
            'must_change_password' => false,
        ]);

        DB::table('employee_roles')->insert([
            'employee_id' => $employee->id,
            'role_id' => $roleId,
        ]);
        DB::table('employee_role_history')->insert([
            'employee_id' => $employee->id,
            'previous_role_id' => null,
            'new_role_id' => $roleId,
            'actor_employee_id' => $actorId ?? $employee->id,
            'occurred_at' => $now,
        ]);

        $this->command?->info("Created {$account['role']}: {$account['email']}");

        return (int) $employee->id;
    }
}
