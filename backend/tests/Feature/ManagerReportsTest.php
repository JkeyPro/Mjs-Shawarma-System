<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_dashboard_aggregates_server_side_using_explicit_status_and_event_dates(): void
    {
        [$manager, $managerId, $customerProfileId, $locationId, $addressId, $productId] = $this->createFixtures();
        $completedOrderId = $this->createOrder(
            customerProfileId: $customerProfileId,
            locationId: $locationId,
            addressId: $addressId,
            status: 'completed',
            paymentStatus: 'partially_refunded',
            number: 'REPORT-COMPLETE-001',
            total: '120.00',
            submittedAt: '2026-03-10 02:00:00+00:00',
            completedAt: '2026-03-10 03:00:00+00:00',
        );
        $completedPaymentId = DB::table('payments')->insertGetId([
            'order_id' => $completedOrderId,
            'method' => 'gcash',
            'status' => 'partially_refunded',
            'original_amount' => '120.00',
            'remaining_refundable_amount' => '100.00',
            'created_at' => '2026-03-10 02:00:00+00:00',
            'updated_at' => '2026-03-10 04:00:00+00:00',
        ]);
        DB::table('order_items')->insert([
            'order_id' => $completedOrderId,
            'product_id' => $productId,
            'product_name_snapshot' => '=SUM(1,1)',
            'unit_price_snapshot' => '50.00',
            'quantity' => 2,
            'line_total_snapshot' => '100.00',
            'created_at' => '2026-03-10 02:00:00+00:00',
        ]);

        $cancelledOrderId = $this->createOrder(
            customerProfileId: $customerProfileId,
            locationId: $locationId,
            addressId: $addressId,
            status: 'cancelled',
            paymentStatus: 'cancelled',
            number: 'REPORT-CANCELLED-001',
            total: '500.00',
            submittedAt: '2026-03-10 04:00:00+00:00',
            completedAt: null,
        );
        DB::table('payments')->insert([
            'order_id' => $cancelledOrderId,
            'method' => 'gcash',
            'status' => 'cancelled',
            'original_amount' => '500.00',
            'remaining_refundable_amount' => '0.00',
            'created_at' => '2026-03-10 04:00:00+00:00',
            'updated_at' => '2026-03-10 04:00:00+00:00',
        ]);
        DB::table('order_items')->insert([
            'order_id' => $cancelledOrderId,
            'product_id' => $productId,
            'product_name_snapshot' => 'Historic Shawarma',
            'unit_price_snapshot' => '50.00',
            'quantity' => 10,
            'line_total_snapshot' => '500.00',
            'created_at' => '2026-03-10 04:00:00+00:00',
        ]);

        $this->createOrder(
            customerProfileId: $customerProfileId,
            locationId: $locationId,
            addressId: $addressId,
            status: 'confirmed',
            paymentStatus: 'unpaid',
            number: 'REPORT-BOUNDARY-001',
            total: '1.00',
            submittedAt: '2026-03-09 16:00:00+00:00',
            completedAt: null,
        );
        $this->createOrder(
            customerProfileId: $customerProfileId,
            locationId: $locationId,
            addressId: $addressId,
            status: 'confirmed',
            paymentStatus: 'unpaid',
            number: 'REPORT-OUTSIDE-001',
            total: '1.00',
            submittedAt: '2026-03-09 15:59:59+00:00',
            completedAt: null,
        );

        $this->createCompletedRefund($completedPaymentId, $completedOrderId, $managerId);
        $this->createPromotionUsage($cancelledOrderId, $customerProfileId, $managerId);
        $this->createInventoryReceipt($locationId);
        DB::table('delivery_attempts')->insert([
            'order_id' => $completedOrderId,
            'attempt_number' => 1,
            'outcome' => 'successful',
            'failure_reason' => null,
            'recorded_by_employee_id' => $managerId,
            'recorded_at' => '2026-03-10 05:00:00+00:00',
            'created_at' => '2026-03-10 03:30:00+00:00',
        ]);

        $response = $this->actingAs($manager)
            ->getJson('/api/manager/reports?from=2026-03-10&to=2026-03-10')
            ->assertOk()
            ->assertJsonPath('date_range.timezone', 'Asia/Manila')
            ->assertJsonPath('reports.orders.submitted_count', 3)
            ->assertJsonPath('reports.sales.gross_completed_paid_order_count', 1)
            ->assertJsonPath('reports.sales.gross_completed_paid_amount_php', '120.00')
            ->assertJsonPath('reports.sales.net_completed_paid_amount_php', '100.00')
            ->assertJsonPath('reports.sales.refunds_issued_count', 1)
            ->assertJsonPath('reports.sales.refunds_issued_amount_php', '20.00')
            ->assertJsonPath('reports.products.0.quantity_sold', 2)
            ->assertJsonPath('reports.products.0.gross_item_amount_php', '100.00')
            ->assertJsonPath('reports.promotions.0.redemption_count', 1)
            ->assertJsonPath('reports.promotions.0.cancelled_or_expired_order_count', 1)
            ->assertJsonPath('reports.inventory.0.on_hand_quantity_delta', '5.000000')
            ->assertJsonPath('reports.locations.0.completed_order_count', 1)
            ->assertJsonPath('reports.delivery.success_rate_percent', '100.00');

        $this->assertStringNotContainsString('09170000000', $response->getContent());
        $csv = $this->get('/api/manager/reports/export?report=products&format=csv&from=2026-03-10&to=2026-03-10');
        $this->assertStringContainsString("'=SUM(1,1)", $csv->streamedContent());
    }

    public function test_report_exports_support_csv_pdf_and_reject_invalid_ranges_or_non_managers(): void
    {
        [$manager] = $this->createFixtures();

        $this->actingAs($manager)
            ->getJson('/api/manager/reports?from=2026-03-11&to=2026-03-10')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $csv = $this->get('/api/manager/reports/export?report=sales&format=csv&from=2026-03-10&to=2026-03-10');
        $csv->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('Gross completed paid order value', $csv->streamedContent());
        $this->assertStringContainsString('Net completed paid order value', $csv->streamedContent());

        $pdf = $this->get('/api/manager/reports/export?report=orders&format=pdf&from=2026-03-10&to=2026-03-10');
        $pdf->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $customer = $this->createCustomerUser();
        $this->actingAs($customer)
            ->getJson('/api/manager/reports')
            ->assertForbidden();
    }

    private function createFixtures(): array
    {
        $now = Carbon::parse('2026-03-10 00:00:00+00:00');
        $managerUserId = DB::table('users')->insertGetId([
            'name' => 'Reports manager',
            'email' => 'reports-manager-'.uniqid().'@example.test',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $managerId = DB::table('employees')->insertGetId([
            'user_id' => $managerUserId,
            'employee_number' => 'REPORT-MANAGER-'.uniqid(),
            'full_name' => 'Reports Manager',
            'hired_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $managerId,
            'role_id' => DB::table('roles')->where('name', 'manager')->value('id'),
        ]);

        $customerUserId = DB::table('users')->insertGetId([
            'name' => 'Reports customer',
            'email' => 'reports-customer-'.uniqid().'@example.test',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $customerProfileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $customerUserId,
            'full_name' => 'Reports Customer',
            'mobile_number' => '09170000000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'REPORT-LOCATION-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Reports Branch',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Reports Barangay',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $customerProfileId,
            'recipient_full_name' => 'Reports Customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Reports address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $productId = DB::table('products')->insertGetId([
            'sku' => 'REPORT-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Current Product Name',
            'base_price' => '60.00',
            'is_active' => true,
            'is_available' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            User::query()->findOrFail($managerUserId),
            $managerId,
            $customerProfileId,
            $locationId,
            $addressId,
            $productId,
        ];
    }

    private function createOrder(
        int $customerProfileId,
        int $locationId,
        int $addressId,
        string $status,
        string $paymentStatus,
        string $number,
        string $total,
        string $submittedAt,
        ?string $completedAt,
    ): int {
        return (int) DB::table('orders')->insertGetId([
            'order_number' => $number,
            'customer_profile_id' => $customerProfileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => $status,
            'payment_status' => $paymentStatus,
            'subtotal_snapshot' => $total,
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '0.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => $total,
            'submitted_at' => $submittedAt,
            'completed_at' => $completedAt,
            'created_at' => $submittedAt,
            'updated_at' => $submittedAt,
        ]);
    }

    private function createCompletedRefund(int $paymentId, int $orderId, int $managerId): void
    {
        $now = '2026-03-10 04:00:00+00:00';
        $refundId = DB::table('refunds')->insertGetId([
            'payment_id' => $paymentId,
            'order_id' => $orderId,
            'status' => 'requested',
            'amount' => '20.00',
            'reason' => 'Report refund fixture',
            'requested_by_employee_id' => $managerId,
            'requested_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('refunds')->where('id', $refundId)->update([
            'status' => 'approved',
            'reviewed_by_employee_id' => $managerId,
            'reviewed_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('refunds')->where('id', $refundId)->update([
            'status' => 'processing',
            'processing_started_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('refunds')->where('id', $refundId)->update([
            'status' => 'refunded',
            'refunded_at' => $now,
            'actual_gcash_refund_reference' => 'REPORT-REFUND-REF',
            'completion_evidence_metadata' => 'Report refund evidence description',
            'completed_by_employee_id' => $managerId,
            'updated_at' => $now,
        ]);
    }

    private function createPromotionUsage(int $orderId, int $customerProfileId, int $managerId): void
    {
        $now = '2026-03-10 02:00:00+00:00';
        $promotionId = DB::table('promotions')->insertGetId([
            'code' => 'REPORT10',
            'name' => 'Report promotion',
            'type' => 'product',
            'discount_type' => 'fixed_amount',
            'discount_value' => '10.00',
            'minimum_eligible_subtotal' => '0.00',
            'customer_scope' => 'all',
            'starts_at' => '2026-03-01 00:00:00+00:00',
            'is_active' => true,
            'online_only' => true,
            'created_by_employee_id' => $managerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('order_promotions')->insert([
            'order_id' => $orderId,
            'promotion_id' => $promotionId,
            'code_snapshot' => 'REPORT10',
            'name_snapshot' => 'Report promotion',
            'type_snapshot' => 'product',
            'discount_type_snapshot' => 'fixed_amount',
            'discount_value_snapshot' => '10.00',
            'eligible_subtotal_snapshot' => '100.00',
            'discount_amount_snapshot' => '10.00',
            'eligible_product_ids_snapshot' => '[]',
            'created_at' => $now,
        ]);
        DB::table('promotion_usages')->insert([
            'promotion_id' => $promotionId,
            'order_id' => $orderId,
            'customer_profile_id' => $customerProfileId,
            'used_at' => $now,
        ]);
    }

    private function createInventoryReceipt(int $locationId): void
    {
        $now = '2026-03-10 06:00:00+00:00';
        $accountId = DB::table('inventory_accounts')->insertGetId([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $ingredientId = DB::table('ingredients')->insertGetId([
            'code' => 'REPORT-INGREDIENT-'.strtoupper(bin2hex(random_bytes(3))),
            'name' => 'Report Ingredient',
            'unit' => 'gram',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('inventory_transactions')->insert([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'transaction_type' => 'receipt',
            'quantity_change' => '5.000000',
            'on_hand_before' => '0.000000',
            'on_hand_after' => '5.000000',
            'reserved_before' => '0.000000',
            'reserved_after' => '0.000000',
            'occurred_at' => $now,
        ]);
    }

    private function createCustomerUser(): User
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Reports non-manager',
            'email' => 'reports-nonmanager-'.uniqid().'@example.test',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::query()->findOrFail($userId);
    }
}
