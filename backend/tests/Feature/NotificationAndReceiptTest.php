<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class NotificationAndReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_read_only_their_own_notifications_and_mark_them_read(): void
    {
        $customer = $this->createCustomer('notification-customer');
        $otherCustomer = $this->createCustomer('notification-other');
        $firstId = $this->insertNotification((int) $customer->id, 'customer');
        $secondId = $this->insertNotification((int) $customer->id, 'customer');
        $otherId = $this->insertNotification((int) $otherCustomer->id, 'customer');

        $this->actingAs($customer)
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'notifications.data');
        $this->actingAs($customer)
            ->patchJson("/api/notifications/{$firstId}/read")
            ->assertOk()
            ->assertJsonPath('notification.id', $firstId);
        $this->actingAs($otherCustomer)
            ->patchJson("/api/notifications/{$firstId}/read")
            ->assertNotFound();
        $this->actingAs($customer)
            ->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('updated_count', 1);

        $this->assertDatabaseHas('notifications', ['id' => $firstId]);
        $this->assertDatabaseHas('notifications', ['id' => $secondId]);
        $this->assertDatabaseHas('notifications', ['id' => $otherId, 'read_at' => null]);
        $this->assertSame(
            2,
            DB::table('notifications')
                ->where('recipient_user_id', $customer->id)
                ->whereNotNull('read_at')
                ->count(),
        );
    }

    public function test_staff_notifications_are_limited_to_assigned_cashier_locations(): void
    {
        [, $orderId, $locationA, $manager, $cashierA, $cashierB] =
            $this->createStaffNotificationFixture();

        $this->assertSame(2, app(NotificationService::class)->notifyStaffForOrder(
            $orderId,
            'order_submitted',
            'New order',
            'An order is ready for staff review.',
        ));
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseHas('notifications', [
            'recipient_user_id' => $manager->id,
            'recipient_type' => 'staff',
            'location_id' => $locationA,
        ]);
        $this->assertDatabaseHas('notifications', [
            'recipient_user_id' => $cashierA->id,
            'recipient_type' => 'staff',
            'location_id' => $locationA,
        ]);
        $this->assertDatabaseMissing('notifications', [
            'recipient_user_id' => $cashierB->id,
        ]);

        $this->actingAs($cashierB)
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(0, 'notifications.data');
        $this->actingAs($cashierA)
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'notifications.data');
        $this->actingAs($manager)
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'notifications.data');
    }

    public function test_receipt_requires_order_owner_or_authorized_staff_and_completed_paid_order(): void
    {
        [$customer, $otherCustomer, $manager, $cashier, $orderId, $paymentId] =
            $this->createReceiptFixture();

        $receipt = $this->actingAs($customer)->get("/api/orders/{$orderId}/receipt");
        $receipt->assertOk();
        $this->assertSame('application/pdf', $receipt->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-', $receipt->getContent());

        $this->actingAs($otherCustomer)
            ->getJson("/api/orders/{$orderId}/receipt")
            ->assertForbidden();
        $this->actingAs($cashier)
            ->get("/api/orders/{$orderId}/receipt")
            ->assertOk();
        $this->actingAs($manager)
            ->get("/api/orders/{$orderId}/receipt")
            ->assertOk();

        DB::table('payments')->where('id', $paymentId)->update(['status' => 'pending_verification']);
        $this->actingAs($customer)
            ->getJson("/api/orders/{$orderId}/receipt")
            ->assertNotFound();
    }

    private function createCustomer(string $prefix): User
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => $prefix,
            'email' => $prefix.'-'.uniqid().'@example.com',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('customer_profiles')->insert([
            'user_id' => $userId,
            'full_name' => $prefix,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::findOrFail($userId);
    }

    private function insertNotification(int $userId, string $recipientType): int
    {
        return (int) DB::table('notifications')->insertGetId([
            'recipient_user_id' => $userId,
            'recipient_type' => $recipientType,
            'location_id' => null,
            'order_id' => null,
            'type' => 'test',
            'title' => 'Test notification',
            'body' => 'Test notification body.',
            'read_at' => null,
            'created_at' => now(),
        ]);
    }

    private function createStaffNotificationFixture(): array
    {
        $customer = $this->createCustomer('notification-staff-customer');
        $locationA = $this->createLocation('NOTIFY-A');
        $locationB = $this->createLocation('NOTIFY-B');
        $manager = $this->createEmployee('manager', null, null);
        $cashierA = $this->createEmployee('cashier', $locationA, (int) $manager->employee->id);
        $cashierB = $this->createEmployee('cashier', $locationB, (int) $manager->employee->id);
        $orderId = $this->createOrder($customer, $locationA);

        return [$customer, $orderId, $locationA, $manager, $cashierA, $cashierB];
    }

    private function createReceiptFixture(): array
    {
        $customer = $this->createCustomer('receipt-customer');
        $otherCustomer = $this->createCustomer('receipt-other');
        $locationId = $this->createLocation('RECEIPT-A');
        $manager = $this->createEmployee('manager', null, null);
        $cashier = $this->createEmployee('cashier', $locationId, (int) $manager->employee->id);
        $orderId = $this->createOrder($customer, $locationId);
        $productId = DB::table('products')->insertGetId([
            'sku' => 'RECEIPT-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Receipt Product',
            'base_price' => '100.00',
            'is_active' => true,
            'is_available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_id' => $orderId,
            'product_id' => $productId,
            'product_name_snapshot' => 'Historical Shawarma',
            'unit_price_snapshot' => '100.00',
            'quantity' => 1,
            'line_total_snapshot' => '100.00',
            'created_at' => now(),
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'order_id' => $orderId,
            'method' => 'gcash',
            'status' => 'paid',
            'original_amount' => '100.00',
            'remaining_refundable_amount' => '100.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$customer, $otherCustomer, $manager, $cashier, $orderId, $paymentId];
    }

    private function createOrder(User $customer, int $locationId): int
    {
        $now = now();
        $profileId = (int) $customer->customerProfile->id;
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Test Barangay '.uniqid(),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $profileId,
            'recipient_full_name' => 'Test customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Test address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) DB::table('orders')->insertGetId([
            'order_number' => 'TEST-'.strtoupper(bin2hex(random_bytes(5))),
            'customer_profile_id' => $profileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => 'completed',
            'payment_status' => 'paid',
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
    }

    private function createLocation(string $code): int
    {
        return (int) DB::table('locations')->insertGetId([
            'location_code' => $code.'-'.strtoupper(bin2hex(random_bytes(3))),
            'name' => $code,
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createEmployee(
        string $roleName,
        ?int $locationId,
        ?int $assigningManagerId,
    ): User {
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
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => DB::table('roles')->where('name', $roleName)->value('id'),
        ]);
        if ($locationId !== null && $assigningManagerId !== null) {
            DB::table('employee_location_assignments')->insert([
                'employee_id' => $employeeId,
                'location_id' => $locationId,
                'assigned_at' => $now,
                'revoked_at' => null,
                'assigned_by_employee_id' => $assigningManagerId,
            ]);
        }

        return User::findOrFail($userId);
    }
}
