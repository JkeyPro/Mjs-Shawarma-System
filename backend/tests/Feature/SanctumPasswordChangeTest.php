<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class SanctumPasswordChangeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']);
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_manager_password_change_revokes_only_the_managers_tokens_and_login_logout_still_work(): void
    {
        [$manager, $employeeId] = $this->createManager();
        $managerTokenId = $manager->createToken('before-password-change')->accessToken->getKey();
        $otherUser = $this->createUser();
        $otherTokenId = $otherUser->createToken('unrelated-user-session')->accessToken->getKey();

        $this->actingAs($manager)
            ->withHeader('Origin', 'http://localhost:5173')
            ->putJson('/api/account/password', [
                'current_password' => 'temporary-password',
                'password' => 'new-secure-password',
                'password_confirmation' => 'new-secure-password',
            ])
            ->assertOk()
            ->assertJsonPath('password_changed', true)
            ->assertJsonPath('logged_out', true);

        $this->assertTrue(Hash::check('new-secure-password', $manager->fresh()->password));
        $this->assertDatabaseHas('employees', [
            'id' => $employeeId,
            'must_change_password' => false,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $manager->id,
            'session_version' => 2,
        ]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $managerTokenId]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherTokenId]);

        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/login', [
                'email' => $manager->email,
                'password' => 'new-secure-password',
            ])->assertOk()
            ->assertJsonPath('user.id', $manager->id);

        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertJsonPath('logged_out', true);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherTokenId]);
    }

    public function test_password_change_rolls_back_if_token_revocation_fails(): void
    {
        [$manager, $employeeId] = $this->createManager();
        DB::statement(
            'ALTER TABLE public.personal_access_tokens RENAME TO personal_access_tokens_revoke_failure'
        );

        $this->actingAs($manager)
            ->withHeader('Origin', 'http://localhost:5173')
            ->putJson('/api/account/password', [
                'current_password' => 'temporary-password',
                'password' => 'new-secure-password',
                'password_confirmation' => 'new-secure-password',
            ])
            ->assertStatus(500);

        $this->assertTrue(Hash::check('temporary-password', $manager->fresh()->password));
        $this->assertDatabaseHas('users', [
            'id' => $manager->id,
            'session_version' => 1,
        ]);
        $this->assertDatabaseHas('employees', [
            'id' => $employeeId,
            'must_change_password' => true,
        ]);
    }

    private function createManager(): array
    {
        $now = now();
        $email = 'manager-'.strtolower(bin2hex(random_bytes(5))).'@example.test';
        $userId = DB::table('users')->insertGetId([
            'name' => 'Test manager',
            'email' => $email,
            'password' => Hash::make('temporary-password'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => 'MGR-'.strtoupper(bin2hex(random_bytes(4))),
            'full_name' => 'Test manager',
            'hired_at' => $now,
            'must_change_password' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => DB::table('roles')->where('name', 'manager')->value('id'),
        ]);

        return [User::query()->findOrFail($userId), $employeeId];
    }

    private function createUser(): User
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Unrelated test user',
            'email' => 'other-'.strtolower(bin2hex(random_bytes(5))).'@example.test',
            'password' => Hash::make('unused-test-password'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::query()->findOrFail($userId);
    }
}
