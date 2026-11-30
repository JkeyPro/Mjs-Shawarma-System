<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_search_orders_without_receiving_private_payment_evidence_metadata(): void
    {
        [$manager, $locationId, $customerProfileId] = $this->createManagerAndCustomer();
        $now = now();
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Manager Test Barangay',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $customerProfileId,
            'recipient_full_name' => 'Test Customer',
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
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'MANAGER-TEST-ORDER',
            'customer_profile_id' => $customerProfileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => 'pending_payment',
            'payment_status' => 'pending_verification',
            'subtotal_snapshot' => '120.00',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '25.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '145.00',
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'order_id' => $orderId,
            'method' => 'gcash',
            'status' => 'pending_verification',
            'original_amount' => '145.00',
            'remaining_refundable_amount' => '0.00',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('payment_attempts')->insert([
            'payment_id' => $paymentId,
            'order_id' => $orderId,
            'method' => 'gcash',
            'status' => 'pending_verification',
            'submitted_amount' => '145.00',
            'gcash_reference' => 'MANAGER-REF-001',
            'evidence_metadata' => 'private-evidence-storage-marker',
            'submitted_by_customer_profile_id' => $customerProfileId,
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $response = $this->actingAs($manager)->getJson('/api/manager/orders?search=MANAGER-TEST-ORDER')
            ->assertOk()
            ->assertJsonPath('orders.data.0.id', $orderId)
            ->assertJsonPath('orders.data.0.payment.attempts.0.gcash_reference', 'MANAGER-REF-001');

        $this->assertStringNotContainsString(
            'private-evidence-storage-marker',
            $response->getContent(),
        );
    }

    public function test_active_manager_can_update_minimum_order_and_non_managers_are_forbidden(): void
    {
        [$manager, , , $customer] = $this->createManagerAndCustomer();

        $this->actingAs($customer)
            ->putJson('/api/manager/settings/minimum-order', [
                'enabled' => true,
                'amount' => '150.00',
            ])
            ->assertForbidden();

        $this->actingAs($manager)
            ->putJson('/api/manager/settings/minimum-order', [
                'enabled' => true,
                'amount' => '150.00',
            ])
            ->assertOk()
            ->assertJsonPath('minimum_order_enabled', true)
            ->assertJsonPath('minimum_order_amount', '150.00');

        $this->assertDatabaseHas('app_settings', [
            'key' => 'minimum_order_enabled',
            'value' => 'true',
        ]);
        $this->assertDatabaseHas('app_settings', [
            'key' => 'minimum_order_amount',
            'value' => '150.00',
        ]);

        $this->actingAs($manager)
            ->putJson('/api/manager/settings/minimum-order', [
                'enabled' => true,
                'amount' => '0.00',
            ])
            ->assertUnprocessable();
    }

    public function test_manager_can_update_gcash_instructions_and_payment_deadline(): void
    {
        [$manager] = $this->createManagerAndCustomer();

        $this->actingAs($manager)
            ->putJson('/api/manager/settings/gcash-instructions', [
                'display_name' => 'MJ Shawarma',
                'mobile_number' => '09171234567',
            ])
            ->assertOk()
            ->assertJsonPath('updated', true);

        $this->putJson('/api/manager/settings/gcash-deadline', [
            'minutes' => 45,
        ])->assertOk()->assertJsonPath('updated', true);

        $this->getJson('/api/manager/settings')
            ->assertOk()
            ->assertJsonPath('gcash_display_name', 'MJ Shawarma')
            ->assertJsonPath('gcash_mobile_number', '09171234567')
            ->assertJsonPath('gcash_payment_deadline_minutes', '45');
    }

    public function test_manager_can_create_and_edit_promotion_eligibility(): void
    {
        [$manager, , $customerProfileId] = $this->createManagerAndCustomer();
        $now = now();
        $productId = DB::table('products')->insertGetId([
            'sku' => 'MANAGER-PROMO-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Promotion Product',
            'base_price' => '100.00',
            'is_active' => true,
            'is_available' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $payload = [
            'code' => '  lunch-10 ',
            'name' => 'Lunch discount',
            'type' => 'product',
            'discount_type' => 'percentage',
            'discount_value' => '10.00',
            'maximum_discount' => '25.00',
            'minimum_eligible_subtotal' => '50.00',
            'total_usage_limit' => 20,
            'per_customer_usage_limit' => 1,
            'customer_scope' => 'selected',
            'eligible_customer_ids' => [$customerProfileId],
            'eligible_product_ids' => [$productId],
            'starts_at' => $now->copy()->subDay()->format('Y-m-d H:i:s'),
            'ends_at' => $now->copy()->addDay()->format('Y-m-d H:i:s'),
            'is_active' => true,
        ];

        $created = $this->actingAs($manager)
            ->postJson('/api/manager/promotions', $payload)
            ->assertCreated()
            ->assertJsonPath('promotion.code', 'LUNCH-10')
            ->assertJsonPath('promotion.products.0.id', $productId)
            ->assertJsonPath('promotion.eligible_customers.0.id', $customerProfileId);
        $promotionId = $created->json('promotion.id');

        $payload['code'] = 'lunch-15';
        $payload['name'] = 'Lunch fixed discount';
        $payload['discount_type'] = 'fixed_amount';
        $payload['discount_value'] = '15.00';
        $payload['maximum_discount'] = null;
        $payload['customer_scope'] = 'all';
        $payload['eligible_customer_ids'] = [];

        $this->putJson("/api/manager/promotions/{$promotionId}", $payload)
            ->assertOk()
            ->assertJsonPath('promotion.code', 'LUNCH-15')
            ->assertJsonPath('promotion.discount_type', 'fixed_amount')
            ->assertJsonPath('promotion.eligible_customers', []);

        $this->assertDatabaseHas('promotion_products', [
            'promotion_id' => $promotionId,
            'product_id' => $productId,
        ]);
        $this->assertDatabaseMissing('promotion_customers', [
            'promotion_id' => $promotionId,
            'customer_profile_id' => $customerProfileId,
        ]);
    }

    public function test_manager_can_review_paginated_promotion_redemption_history(): void
    {
        [$manager, $locationId, $customerProfileId, $customer] = $this->createManagerAndCustomer();
        $now = now();
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Promotion History Barangay',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $customerProfileId,
            'recipient_full_name' => 'Test Customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Promotion history address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'PROMOTION-HISTORY-ORDER',
            'customer_profile_id' => $customerProfileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
            'subtotal_snapshot' => '100.00',
            'product_discount_snapshot' => '5.00',
            'delivery_fee_snapshot' => '25.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '120.00',
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $managerId = DB::table('employees')->where('user_id', $manager->id)->value('id');
        $promotionId = DB::table('promotions')->insertGetId([
            'code' => 'HISTORY5',
            'name' => 'History discount',
            'type' => 'product',
            'discount_type' => 'fixed_amount',
            'discount_value' => '5.00',
            'maximum_discount' => null,
            'minimum_eligible_subtotal' => '0.00',
            'total_usage_limit' => null,
            'per_customer_usage_limit' => null,
            'customer_scope' => 'all',
            'starts_at' => $now->copy()->subDay(),
            'ends_at' => null,
            'is_active' => true,
            'online_only' => true,
            'created_by_employee_id' => $managerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('order_promotions')->insert([
            'order_id' => $orderId,
            'promotion_id' => $promotionId,
            'code_snapshot' => 'HISTORY5',
            'name_snapshot' => 'History discount',
            'type_snapshot' => 'product',
            'discount_type_snapshot' => 'fixed_amount',
            'discount_value_snapshot' => '5.00',
            'eligible_subtotal_snapshot' => '100.00',
            'discount_amount_snapshot' => '5.00',
            'eligible_product_ids_snapshot' => '[]',
            'created_at' => $now,
        ]);
        DB::table('promotion_usages')->insert([
            'promotion_id' => $promotionId,
            'order_id' => $orderId,
            'customer_profile_id' => $customerProfileId,
            'used_at' => $now,
        ]);

        $this->actingAs($manager)
            ->getJson("/api/manager/promotions/{$promotionId}/usages?per_page=1")
            ->assertOk()
            ->assertJsonPath('usages.total', 1)
            ->assertJsonPath('usages.data.0.order_number', 'PROMOTION-HISTORY-ORDER')
            ->assertJsonPath('usages.data.0.customer_name', 'Test Customer')
            ->assertJsonPath('usages.data.0.discount_amount_snapshot', '5.00');

        $this->actingAs($customer)
            ->getJson("/api/manager/promotions/{$promotionId}/usages")
            ->assertForbidden();
    }

    private function createManagerAndCustomer(): array
    {
        $now = now();
        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'MANAGER-TEST',
            'name' => 'Manager Test Location',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $manager = $this->createUser('manager@example.test');
        $managerId = DB::table('employees')->insertGetId([
            'user_id' => $manager->id,
            'employee_number' => 'MGR-MANAGER-TEST',
            'full_name' => 'Test Manager',
            'hired_at' => $now,
            'terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $managerId,
            'role_id' => DB::table('roles')->where('name', 'manager')->value('id'),
        ]);

        $customer = $this->createUser('customer@example.test');
        $customerProfileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $customer->id,
            'full_name' => 'Test Customer',
            'mobile_number' => '09170000000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$manager, $locationId, $customerProfileId, $customer];
    }

    private function createUser(string $email): User
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'name' => 'Manager test user',
            'email' => $email,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::query()->findOrFail($userId);
    }
}
