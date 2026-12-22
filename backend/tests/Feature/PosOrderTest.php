<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\OrderLifecycleService;
use App\Services\PosOrderService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class PosOrderTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        DB::statement('TRUNCATE TABLE public.orders CASCADE');

        parent::tearDown();
    }

    public function test_anonymous_cash_order_reserves_inventory_and_completes_through_counter_handoff(): void
    {
        [$cashier, $locationId, $accountId, $ingredientId, $productId] = $this->createFixtures();

        $order = app(PosOrderService::class)->create(
            $cashier,
            $accountId,
            null,
            [['product_id' => $productId, 'quantity' => 2]],
            'cash',
        );

        $this->assertSame('pos', $order['order_channel']);
        $this->assertSame('confirmed', $order['status']);
        $this->assertSame('paid', $order['payment_status']);
        $this->assertSame('24.00', $order['total']);
        $this->assertDatabaseHas('orders', [
            'id' => $order['id'],
            'customer_profile_id' => null,
            'assigned_location_id' => $locationId,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('payment_attempts', [
            'order_id' => $order['id'],
            'method' => 'cash',
            'status' => 'paid',
            'submitted_by_employee_id' => $cashier->id,
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '10.000000',
            'reserved_quantity' => '2.500000',
        ]);

        $lifecycle = app(OrderLifecycleService::class);
        $this->assertSame('preparing', $lifecycle->updatePreparationStatus(
            $order['id'],
            $cashier,
            'preparing',
        )['order_status']);
        $this->assertSame('ready', $lifecycle->updatePreparationStatus(
            $order['id'],
            $cashier,
            'ready',
        )['order_status']);
        $this->assertSame('completed', $lifecycle->updatePreparationStatus(
            $order['id'],
            $cashier,
            'completed',
        )['order_status']);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '7.500000',
            'reserved_quantity' => '0.000000',
        ]);
    }

    public function test_insufficient_inventory_rolls_back_order_and_reservation(): void
    {
        [$cashier, , $accountId, $ingredientId, $productId] = $this->createFixtures(
            onHand: '1.000000',
        );

        try {
            app(PosOrderService::class)->create(
                $cashier,
                $accountId,
                null,
                [['product_id' => $productId, 'quantity' => 2]],
                'cash',
            );
            $this->fail('A POS order with insufficient ingredients unexpectedly succeeded.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('inventory', $exception->errors());
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '1.000000',
            'reserved_quantity' => '0.000000',
        ]);
    }

    public function test_pos_gcash_can_be_retried_after_rejection_and_cancelled_by_assigned_cashier(): void
    {
        [$cashier, , $accountId, , $productId] = $this->createFixtures();
        $now = now();
        foreach ([
            'gcash_payment_deadline_minutes' => '30',
            'gcash_display_name' => 'MJ Shawarma',
            'gcash_mobile_number' => '09170000000',
        ] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_at' => $now],
            );
        }
        Storage::fake('local');
        $order = app(PosOrderService::class)->create(
            $cashier,
            $accountId,
            null,
            [['product_id' => $productId, 'quantity' => 1]],
            'gcash',
        );
        $user = User::query()->findOrFail($cashier->user_id);
        $this->actingAs($user);

        $firstAttempt = $this->submitPosGcashAttempt($order['id'], 'POS-REF-001')
            ->assertCreated()
            ->json('payment_attempt_id');
        $this->postJson("/api/payment-attempts/{$firstAttempt}/reject", [
            'rejection_reason' => 'Reference could not be verified.',
        ])->assertOk()->assertJsonPath('status', 'rejected');

        $secondAttempt = $this->submitPosGcashAttempt($order['id'], 'POS-REF-002')
            ->assertCreated()
            ->json('payment_attempt_id');
        $this->postJson("/api/pos/orders/{$order['id']}/cancel-payment", [
            'reason' => 'Customer changed their mind.',
        ])->assertOk()->assertJsonPath('order.payment_status', 'cancelled');

        $this->assertDatabaseCount('payment_attempts', 2);
        $this->assertDatabaseHas('payment_attempts', [
            'id' => $firstAttempt,
            'status' => 'cancelled',
            'gcash_reference' => 'POS-REF-001',
        ]);
        $this->assertDatabaseHas('payment_attempts', [
            'id' => $secondAttempt,
            'status' => 'cancelled',
            'gcash_reference' => 'POS-REF-002',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order['id'],
            'status' => 'cancelled',
            'payment_status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $order['id'],
            'status' => 'released',
        ]);
    }

    public function test_only_a_manager_can_void_paid_cash_and_record_partial_return(): void
    {
        [$cashier, , $accountId, , $productId] = $this->createFixtures();
        $manager = Employee::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'manager'))
            ->firstOrFail();
        $order = app(PosOrderService::class)->create(
            $cashier,
            $accountId,
            null,
            [['product_id' => $productId, 'quantity' => 1]],
            'cash',
        );

        try {
            app(OrderLifecycleService::class)->voidPosCashOrder(
                $order['id'],
                $cashier,
                '5.00',
                'Cashier is not authorized.',
            );
            $this->fail('A Cashier unexpectedly voided a paid cash order.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $result = app(OrderLifecycleService::class)->voidPosCashOrder(
            $order['id'],
            $manager,
            '5.00',
            'Customer requested cancellation.',
        );
        $this->assertSame('cancelled', $result['order_status']);
        $this->assertSame('partially_refunded', $result['payment_status']);
        $this->assertSame('5.00', $result['cash_returned']);
        $this->assertDatabaseHas('pos_cash_returns', [
            'order_id' => $order['id'],
            'returned_by_employee_id' => $manager->id,
            'amount' => '5.00',
        ]);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order['id'],
            'status' => 'partially_refunded',
            'remaining_refundable_amount' => '7.00',
        ]);
    }

    public function test_terminated_employee_cannot_change_order_preparation_status(): void
    {
        [$cashier, , $accountId, , $productId] = $this->createFixtures();
        $order = app(PosOrderService::class)->create(
            $cashier,
            $accountId,
            null,
            [['product_id' => $productId, 'quantity' => 1]],
            'cash',
        );
        DB::table('employees')->where('id', $cashier->id)->update([
            'terminated_at' => now()->addSecond(),
        ]);
        $cashier->refresh();

        try {
            app(OrderLifecycleService::class)->updatePreparationStatus(
                $order['id'],
                $cashier,
                'preparing',
            );
            $this->fail('A terminated Cashier unexpectedly changed an order status.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('orders', [
            'id' => $order['id'],
            'status' => 'confirmed',
        ]);
    }

    public function test_independent_transactions_cannot_over_reserve_pos_inventory(): void
    {
        [$cashier, , $accountId, $ingredientId, $productId] = $this->createFixtures(
            onHand: '1.250000',
        );
        config([
            'database.connections.pos_concurrency' => config('database.connections.pgsql'),
        ]);
        DB::purge('pos_concurrency');

        $first = DB::connection('pgsql');
        $second = DB::connection('pos_concurrency');

        try {
            $first->beginTransaction();
            DB::setDefaultConnection('pgsql');
            $firstOrder = app(PosOrderService::class)->create(
                $cashier,
                $accountId,
                null,
                [['product_id' => $productId, 'quantity' => 1]],
                'cash',
            );

            $second->beginTransaction();
            $second->statement("SET LOCAL lock_timeout = '150ms'");
            DB::setDefaultConnection('pos_concurrency');

            try {
                app(PosOrderService::class)->create(
                    $cashier,
                    $accountId,
                    null,
                    [['product_id' => $productId, 'quantity' => 1]],
                    'cash',
                );
                $this->fail('The second independent transaction bypassed the location lock.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) ($exception->errorInfo[0] ?? $exception->getCode()));
            } finally {
                $second->rollBack();
            }

            DB::setDefaultConnection('pgsql');
            $first->commit();
            DB::setDefaultConnection('pos_concurrency');

            try {
                app(PosOrderService::class)->create(
                    $cashier,
                    $accountId,
                    null,
                    [['product_id' => $productId, 'quantity' => 1]],
                    'cash',
                );
                $this->fail('The second POS order over-reserved the remaining ingredients.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('inventory', $exception->errors());
            }
        } finally {
            DB::setDefaultConnection('pgsql');
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
            if ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
            DB::purge('pos_concurrency');
        }

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $firstOrder['id'],
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'reserved_quantity' => '1.250000',
        ]);
    }

    private function createFixtures(string $onHand = '10.000000'): array
    {
        $now = now();
        $manager = $this->createEmployee('manager', 'pos-manager-'.uniqid().'@example.com');
        $cashier = $this->createEmployee('cashier', 'pos-cashier-'.uniqid().'@example.com');
        $locationId = (int) DB::table('locations')->insertGetId([
            'location_code' => 'POS-'.strtoupper(bin2hex(random_bytes(5))),
            'name' => 'POS test branch',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'routing_coordinates_confirmed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_location_assignments')->insert([
            'employee_id' => $cashier->id,
            'location_id' => $locationId,
            'assigned_at' => $now,
            'revoked_at' => null,
            'assigned_by_employee_id' => $manager->id,
        ]);
        $accountId = (int) DB::table('inventory_accounts')->insertGetId([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $ingredientId = (int) DB::table('ingredients')->insertGetId([
            'code' => 'POS-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'POS test ingredient',
            'unit' => 'gram',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $productId = (int) DB::table('products')->insertGetId([
            'sku' => 'POS-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'POS test shawarma',
            'description' => null,
            'base_price' => '12.00',
            'is_active' => true,
            'is_available' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('product_ingredients')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingredientId,
            'quantity_per_unit' => '1.250000',
        ]);
        DB::table('inventory_balances')->insert([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => $onHand,
            'reserved_quantity' => '0.000000',
            'updated_at' => $now,
        ]);

        return [$cashier, $locationId, $accountId, $ingredientId, $productId];
    }

    private function submitPosGcashAttempt(int $orderId, string $reference): TestResponse
    {
        return $this->post("/api/pos/orders/{$orderId}/gcash-attempt", [
            'gcash_reference' => $reference,
            'evidence' => UploadedFile::fake()->createWithContent(
                'pos-proof.png',
                base64_decode(
                    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC',
                    true,
                ),
            ),
        ], ['Accept' => 'application/json']);
    }

    private function createEmployee(string $roleName, string $email): Employee
    {
        $now = now();
        $userId = (int) DB::table('users')->insertGetId([
            'name' => 'POS '.$roleName,
            'email' => $email,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => 'POS-'.strtoupper(bin2hex(random_bytes(5))),
            'full_name' => 'POS '.$roleName,
            'mobile_number' => null,
            'hired_at' => $now,
            'terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => DB::table('roles')->where('name', $roleName)->value('id'),
        ]);

        return Employee::query()->findOrFail($employeeId);
    }
}
