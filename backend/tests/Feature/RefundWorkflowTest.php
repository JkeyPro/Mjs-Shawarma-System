<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Services\RefundService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class RefundWorkflowTest extends TestCase
{
    use DatabaseMigrations;

    public function test_manager_refund_requires_actual_completion_and_tracks_partial_balance(): void
    {
        [$manager, $orderId, $paymentId] = $this->createFixtures();
        $service = app(RefundService::class);

        $first = $service->request($orderId, $manager, '60.00', 'Order issue');
        $this->assertSame('requested', $first['status']);
        $service->approve($first['refund_id'], $manager);
        $this->assertDatabaseHas('refunds', [
            'id' => $first['refund_id'],
            'status' => 'approved',
            'refunded_at' => null,
        ]);
        $service->startProcessing($first['refund_id'], $manager);
        $service->complete($first['refund_id'], $manager, 'REFUND-001', 'GCash transfer evidence');
        $this->assertDatabaseHas('payments', [
            'id' => $paymentId,
            'status' => 'partially_refunded',
            'remaining_refundable_amount' => '40.00',
        ]);

        $second = $service->request($orderId, $manager, '40.00', 'Remaining balance');
        $service->approve($second['refund_id'], $manager);
        $service->startProcessing($second['refund_id'], $manager);
        $service->complete($second['refund_id'], $manager, 'REFUND-002', 'Second transfer evidence');

        $this->assertDatabaseHas('payments', [
            'id' => $paymentId,
            'status' => 'refunded',
            'remaining_refundable_amount' => '0.00',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'payment_status' => 'refunded',
        ]);
        $this->assertDatabaseCount('refund_events', 8);
    }

    public function test_cod_refunds_are_rejected(): void
    {
        [$manager, $orderId] = $this->createFixtures('cod', 'paid');

        try {
            app(RefundService::class)->request($orderId, $manager, '10.00', 'Unsupported COD refund');
            $this->fail('A COD refund request unexpectedly succeeded.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('refund', $exception->errors());
        }

        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_original_payment_amount_is_immutable(): void
    {
        [, , $paymentId] = $this->createFixtures();

        try {
            DB::transaction(fn () => DB::table('payments')
                ->where('id', $paymentId)
                ->update(['original_amount' => '200.00']));
            $this->fail('The original payment amount was unexpectedly changed.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) ($exception->errorInfo[0] ?? $exception->getCode()));
        }

        $this->assertDatabaseHas('payments', [
            'id' => $paymentId,
            'original_amount' => '100.00',
        ]);
    }

    public function test_refund_rejection_and_failure_remain_terminal_without_implicit_retry(): void
    {
        [$manager, $orderId] = $this->createFixtures();
        $service = app(RefundService::class);
        $rejectedId = $service->request($orderId, $manager, '20.00', 'Rejected request')['refund_id'];
        $this->assertSame('rejected', $service->reject($rejectedId, $manager, 'Insufficient evidence')['status']);

        $failedId = $service->request($orderId, $manager, '20.00', 'Failed transfer')['refund_id'];
        $service->approve($failedId, $manager);
        $service->startProcessing($failedId, $manager);
        $this->assertSame('failed', $service->fail($failedId, $manager, 'Transfer was not completed')['status']);

        try {
            $service->startProcessing($failedId, $manager);
            $this->fail('A failed refund unexpectedly entered processing again.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('refund', $exception->errors());
        }
        $this->assertDatabaseHas('refunds', ['id' => $rejectedId, 'status' => 'rejected']);
        $this->assertDatabaseHas('refunds', ['id' => $failedId, 'status' => 'failed']);
    }

    public function test_independent_transactions_cannot_approve_refunds_above_remaining_payment(): void
    {
        [$manager, $orderId] = $this->createFixtures();
        $service = app(RefundService::class);
        $firstRefund = $service->request($orderId, $manager, '60.00', 'First partial refund')['refund_id'];
        $secondRefund = $service->request($orderId, $manager, '60.00', 'Second partial refund')['refund_id'];

        config([
            'database.connections.refund_concurrency' => config('database.connections.pgsql'),
        ]);
        DB::purge('refund_concurrency');
        $first = DB::connection('pgsql');
        $second = DB::connection('refund_concurrency');

        try {
            $first->beginTransaction();
            $service->approve($firstRefund, $manager);

            $second->beginTransaction();
            $second->statement("SET LOCAL lock_timeout = '150ms'");
            DB::setDefaultConnection('refund_concurrency');
            try {
                $service->approve($secondRefund, $manager);
                $this->fail('The second transaction unexpectedly acquired the order lock.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) ($exception->errorInfo[0] ?? $exception->getCode()));
            } finally {
                $second->rollBack();
            }

            DB::setDefaultConnection('pgsql');
            $first->commit();

            DB::setDefaultConnection('refund_concurrency');
            try {
                $service->approve($secondRefund, $manager);
                $this->fail('An over-limit refund was unexpectedly approved after lock release.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('refund', $exception->errors());
            }
        } finally {
            DB::setDefaultConnection('pgsql');
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
            if ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
            DB::purge('refund_concurrency');
        }

        $this->assertDatabaseHas('refunds', ['id' => $firstRefund, 'status' => 'approved']);
        $this->assertDatabaseHas('refunds', ['id' => $secondRefund, 'status' => 'requested']);
    }

    private function createFixtures(string $method = 'gcash', string $paymentStatus = 'paid'): array
    {
        $now = now();
        $customerUserId = DB::table('users')->insertGetId([
            'name' => 'Refund customer',
            'email' => 'refund-customer-'.uniqid().'@example.com',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $profileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $customerUserId,
            'full_name' => 'Refund customer',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $managerUserId = DB::table('users')->insertGetId([
            'name' => 'Refund manager',
            'email' => 'refund-manager-'.uniqid().'@example.com',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $managerId = DB::table('employees')->insertGetId([
            'user_id' => $managerUserId,
            'employee_number' => 'REFUND-'.uniqid(),
            'full_name' => 'Refund manager',
            'hired_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $managerId,
            'role_id' => DB::table('roles')->where('name', 'manager')->value('id'),
        ]);
        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'REFUND-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Refund branch',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Refund Barangay '.uniqid(),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $profileId,
            'recipient_full_name' => 'Refund customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Refund test address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'REFUND-'.strtoupper(bin2hex(random_bytes(5))),
            'customer_profile_id' => $profileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => 'completed',
            'payment_status' => $paymentStatus,
            'subtotal_snapshot' => '100.00',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '0.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '100.00',
            'submitted_at' => $now,
            'completed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'order_id' => $orderId,
            'method' => $method,
            'status' => $paymentStatus,
            'original_amount' => '100.00',
            'remaining_refundable_amount' => '100.00',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [Employee::findOrFail($managerId), $orderId, $paymentId];
    }
}
