<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class DeliveryWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_delivery_notifies_customer_and_manager_can_assign_only_one_redelivery(): void
    {
        [$customerProfileId, $cashierUser, $managerUser, $orderId] = $this->createFixture('ready', 'unpaid');
        $this->actingAs($cashierUser);

        $firstAssignment = $this->postJson("/api/orders/{$orderId}/delivery-attempts", [
            'contractor_full_name' => 'Contractor One',
            'contractor_mobile_number' => '09171111111',
            'vehicle_type' => 'Motorcycle',
            'vehicle_plate_number' => 'ABC123',
        ])->assertCreated();
        $firstAttemptId = (int) $firstAssignment->json('delivery.delivery_attempt_id');

        $this->postJson("/api/delivery-attempts/{$firstAttemptId}/pickup")
            ->assertOk()
            ->assertJsonPath('delivery.order_status', 'out_for_delivery');
        $this->postJson("/api/delivery-attempts/{$firstAttemptId}/outcome", [
            'outcome' => 'failed',
            'failure_reason' => 'Customer not at delivery address',
        ])->assertOk()
            ->assertJsonPath('delivery.order_status', 'delivery_failed');

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'delivery_failed']);
        $this->assertDatabaseHas('delivery_attempts', [
            'order_id' => $orderId,
            'attempt_number' => 1,
            'outcome' => 'failed',
            'failure_reason' => 'Customer not at delivery address',
        ]);
        $this->assertDatabaseHas('notifications', [
            'recipient_type' => 'customer',
            'order_id' => $orderId,
            'type' => 'delivery_failed',
        ]);
        $this->assertSame(
            (int) DB::table('customer_profiles')->where('id', $customerProfileId)->value('user_id'),
            (int) DB::table('notifications')->where('order_id', $orderId)->value('recipient_user_id'),
        );

        $this->postJson("/api/orders/{$orderId}/delivery-attempts", [
            'contractor_full_name' => 'Unauthorized Redelivery',
            'contractor_mobile_number' => '09172222222',
        ])->assertForbidden();

        $this->actingAs($managerUser);
        $secondAssignment = $this->postJson("/api/orders/{$orderId}/delivery-attempts", [
            'contractor_full_name' => 'Contractor Two',
            'contractor_mobile_number' => '09173333333',
        ])->assertCreated()
            ->assertJsonPath('delivery.attempt_number', 2)
            ->assertJsonPath('delivery.order_status', 'ready');
        $secondAttemptId = (int) $secondAssignment->json('delivery.delivery_attempt_id');

        $this->postJson("/api/delivery-attempts/{$secondAttemptId}/pickup")->assertOk();
        $this->postJson("/api/delivery-attempts/{$secondAttemptId}/outcome", [
            'outcome' => 'failed',
            'failure_reason' => 'No safe access to the address',
        ])->assertOk();
        $this->postJson("/api/orders/{$orderId}/delivery-attempts", [
            'contractor_full_name' => 'Third Attempt Not Allowed',
            'contractor_mobile_number' => '09174444444',
        ])->assertUnprocessable();

        $this->postJson("/api/manager/orders/{$orderId}/cancel", [
            'reason' => 'Second delivery attempt was unsuccessful',
        ])->assertOk()
            ->assertJsonPath('order.order_status', 'cancelled');
        $this->assertDatabaseCount('delivery_attempts', 2);
        $this->assertDatabaseCount('delivery_contractor_assignments', 2);
    }

    public function test_successful_delivery_requires_customer_confirmation_or_manager_approved_proof(): void
    {
        [, $cashierUser, , $normalOrderId] = $this->createFixture('ready', 'paid');
        $this->actingAs($cashierUser);

        $normalAttemptId = $this->startDelivery($normalOrderId);
        $this->postJson("/api/delivery-attempts/{$normalAttemptId}/outcome", [
            'outcome' => 'successful',
        ])->assertOk();
        $this->postJson("/api/orders/{$normalOrderId}/delivery-verifications", [
            'verification_type' => 'customer_confirmed',
            'contact_method' => 'phone',
        ])->assertCreated()
            ->assertJsonPath('delivery_verification.completed', true);
        $this->assertDatabaseHas('orders', ['id' => $normalOrderId, 'status' => 'completed']);

        [, $secondCashierUser, $secondManagerUser, $proofOrderId] =
            $this->createFixture('ready', 'paid');
        $this->actingAs($secondCashierUser);
        $proofAttemptId = $this->startDelivery($proofOrderId);
        $this->postJson("/api/delivery-attempts/{$proofAttemptId}/outcome", [
            'outcome' => 'successful',
        ])->assertOk();
        $proofResponse = $this->postJson("/api/orders/{$proofOrderId}/delivery-verifications", [
            'verification_type' => 'proof_provided',
        ])->assertCreated();
        $verificationId = (int) $proofResponse->json('delivery_verification.delivery_verification_id');

        $this->postJson("/api/delivery-verifications/{$verificationId}/review", [
            'decision' => 'approved',
        ])->assertForbidden();
        $this->actingAs($secondManagerUser);
        $this->postJson("/api/delivery-verifications/{$verificationId}/review", [
            'decision' => 'rejected',
            'reason' => 'The contractor confirmation was not sufficiently clear.',
        ])->assertOk()
            ->assertJsonPath('review.completed', false);
        $this->assertDatabaseHas('orders', ['id' => $proofOrderId, 'status' => 'out_for_delivery']);

        $this->actingAs($secondCashierUser);
        $newProof = $this->postJson("/api/orders/{$proofOrderId}/delivery-verifications", [
            'verification_type' => 'proof_provided',
        ])->assertCreated();
        $newVerificationId = (int) $newProof->json('delivery_verification.delivery_verification_id');
        $this->actingAs($secondManagerUser);
        $this->postJson("/api/delivery-verifications/{$newVerificationId}/review", [
            'decision' => 'approved',
        ])->assertOk()
            ->assertJsonPath('review.completed', true);
        $this->assertDatabaseHas('orders', ['id' => $proofOrderId, 'status' => 'completed']);
        $this->assertDatabaseCount('delivery_verification_reviews', 2);
        $this->assertFalse(Schema::hasColumn('delivery_verifications', 'evidence_path'));
    }

    private function startDelivery(int $orderId): int
    {
        $response = $this->postJson("/api/orders/{$orderId}/delivery-attempts", [
            'contractor_full_name' => 'Successful Contractor',
            'contractor_mobile_number' => '09175555555',
        ])->assertCreated();
        $attemptId = (int) $response->json('delivery.delivery_attempt_id');
        $this->postJson("/api/delivery-attempts/{$attemptId}/pickup")->assertOk();

        return $attemptId;
    }

    private function createFixture(string $status, string $paymentStatus): array
    {
        $now = now();
        $customerUserId = DB::table('users')->insertGetId([
            'name' => 'Delivery customer',
            'email' => 'delivery-customer-'.uniqid().'@example.com',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $profileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $customerUserId,
            'full_name' => 'Delivery customer',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'DELIVERY-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Delivery branch',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $managerUser = $this->createEmployee('manager', $locationId, null);
        $managerId = (int) $managerUser->employee->id;
        $cashierUser = $this->createEmployee('cashier', $locationId, $managerId);
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Delivery Barangay '.uniqid(),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $profileId,
            'recipient_full_name' => 'Delivery customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Delivery test address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'DELIVERY-'.strtoupper(bin2hex(random_bytes(5))),
            'customer_profile_id' => $profileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => $status,
            'payment_status' => $paymentStatus,
            'subtotal_snapshot' => '100.00',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '50.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '150.00',
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$profileId, $cashierUser, $managerUser, $orderId];
    }

    private function createEmployee(string $roleName, int $locationId, ?int $assigningManagerId): User
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => ucfirst($roleName),
            'email' => $roleName.'-'.uniqid().'@example.com',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => strtoupper($roleName).'-'.uniqid(),
            'full_name' => ucfirst($roleName),
            'hired_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $roleId = DB::table('roles')->where('name', $roleName)->value('id');
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => $roleId,
        ]);

        if ($assigningManagerId !== null) {
            DB::table('employee_location_assignments')->insert([
                'employee_id' => $employeeId,
                'location_id' => $locationId,
                'assigned_at' => $now,
                'assigned_by_employee_id' => $assigningManagerId,
            ]);
        }

        return User::findOrFail($userId);
    }
}
