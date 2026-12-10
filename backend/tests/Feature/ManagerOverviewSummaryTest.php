<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerOverviewSummaryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_manager_overview_counts_match_existing_list_filters(): void
    {
        [$manager, $managerEmployeeId, $customerProfileId, $addressId, $locationId] = $this->createFixtures();

        $orders = [
            $this->createOrder($customerProfileId, $locationId, $addressId, 'pending_payment', 'pending_verification'),
            $this->createOrder($customerProfileId, $locationId, $addressId, 'delivery_failed', 'paid'),
            $this->createOrder($customerProfileId, $locationId, $addressId, 'confirmed', 'unpaid'),
            $this->createOrder($customerProfileId, $locationId, $addressId, 'confirmed', 'pending_verification'),
        ];

        $this->createRefund($managerEmployeeId, $orders[0], 'requested');
        $this->createRefund($managerEmployeeId, $orders[1], 'approved');

        $this->actingAs($manager);
        $summary = $this->getJson('/api/manager/overview')
            ->assertOk()
            ->json('counts');

        $this->assertSame(
            $this->getJson('/api/manager/orders?payment_status=pending_verification')
                ->assertOk()
                ->json('orders.total'),
            $summary['pending'],
        );
        $this->assertSame(
            $this->getJson('/api/manager/orders?status=delivery_failed')
                ->assertOk()
                ->json('orders.total'),
            $summary['delivery'],
        );
        $this->assertSame(
            $this->getJson('/api/manager/orders?status=confirmed')
                ->assertOk()
                ->json('orders.total'),
            $summary['confirmed'],
        );
        $this->assertSame(
            $this->getJson('/api/manager/refunds?status=requested')
                ->assertOk()
                ->json('refunds.total'),
            $summary['refunds'],
        );

        [$cashier] = $this->createEmployee('cashier');
        $this->actingAs($cashier)
            ->getJson('/api/manager/overview')
            ->assertForbidden();
    }

    private function createFixtures(): array
    {
        $now = now();
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'OVERVIEW-'.$suffix,
            'name' => 'Overview test location '.$suffix,
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        [$manager, $managerEmployeeId] = $this->createEmployee('manager');
        $customer = $this->createUser('overview-customer-'.$suffix.'@example.test');
        $customerProfileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $customer->id,
            'full_name' => 'Overview Test Customer '.$suffix,
            'mobile_number' => $this->randomMobileNumber(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Overview Test Barangay '.$suffix,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $customerProfileId,
            'recipient_full_name' => 'Overview Test Customer '.$suffix,
            'recipient_mobile_number' => $this->randomMobileNumber(),
            'full_address' => 'Overview test address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$manager, $managerEmployeeId, $customerProfileId, $addressId, $locationId];
    }

    private function createOrder(
        int $customerProfileId,
        int $locationId,
        int $addressId,
        string $status,
        string $paymentStatus,
    ): array {
        $now = now();
        $suffix = strtoupper(bin2hex(random_bytes(8)));
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'OVERVIEW-'.$suffix,
            'customer_profile_id' => $customerProfileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => $status,
            'payment_status' => $paymentStatus,
            'subtotal_snapshot' => '100.00',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '0.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '100.00',
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'order_id' => $orderId,
            'method' => 'gcash',
            'status' => $paymentStatus,
            'original_amount' => '100.00',
            'remaining_refundable_amount' => '100.00',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$orderId, $paymentId];
    }

    private function createRefund(int $employeeId, array $order, string $status): void
    {
        [$orderId, $paymentId] = $order;
        $now = now();
        $refundId = DB::table('refunds')->insertGetId([
            'payment_id' => $paymentId,
            'order_id' => $orderId,
            'status' => 'requested',
            'amount' => '10.00',
            'reason' => 'Overview summary test',
            'requested_by_employee_id' => $employeeId,
            'requested_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($status === 'approved') {
            DB::table('refunds')->where('id', $refundId)->update([
                'status' => 'approved',
                'reviewed_by_employee_id' => $employeeId,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function createEmployee(string $roleName): array
    {
        $suffix = strtolower(bin2hex(random_bytes(5)));
        $user = $this->createUser($roleName.'-'.$suffix.'@example.test');
        $now = now();
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => strtoupper($roleName).'-'.strtoupper($suffix),
            'full_name' => ucfirst($roleName).' Overview Test',
            'hired_at' => $now,
            'terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => DB::table('roles')->where('name', $roleName)->value('id'),
        ]);

        return [$user, $employeeId];
    }

    private function createUser(string $email): User
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Overview test user',
            'email' => $email,
            'password' => Hash::make('temporary-password'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::query()->findOrFail($userId);
    }

    private function randomMobileNumber(): string
    {
        return sprintf('09%09d', random_int(0, 999999999));
    }
}
