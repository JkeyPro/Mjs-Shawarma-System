<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PromotionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class PromotionUsageConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_independent_transactions_serialize_and_enforce_total_promotion_usage_limit(): void
    {
        [$profileId, $productId, $promotionId, $orderId] = $this->createFixtures();

        config([
            'database.connections.promotion_concurrency' => config('database.connections.pgsql'),
        ]);
        DB::purge('promotion_concurrency');

        $first = DB::connection('pgsql');
        $second = DB::connection('promotion_concurrency');

        try {
            $first->beginTransaction();
            $this->assertSame(1000, app(PromotionService::class)->calculate(
                customerProfileId: $profileId,
                items: [[
                    'product_id' => $productId,
                    'quantity' => 1,
                    'unit_price_cents' => 10000,
                ]],
                codes: ['LIMITONE'],
                deliveryFeeCents: 5000,
                lockPromotions: true,
            )['product_discount_cents']);

            $first->table('promotion_usages')->insert([
                'promotion_id' => $promotionId,
                'order_id' => $orderId,
                'customer_profile_id' => $profileId,
                'used_at' => now(),
            ]);

            $second->beginTransaction();
            $second->statement("SET LOCAL lock_timeout = '150ms'");
            DB::setDefaultConnection('promotion_concurrency');

            try {
                app(PromotionService::class)->calculate(
                    customerProfileId: $profileId,
                    items: [[
                        'product_id' => $productId,
                        'quantity' => 1,
                        'unit_price_cents' => 10000,
                    ]],
                    codes: ['LIMITONE'],
                    deliveryFeeCents: 5000,
                    lockPromotions: true,
                );
                $this->fail('The second transaction unexpectedly acquired the promotion lock.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) ($exception->errorInfo[0] ?? $exception->getCode()));
            } finally {
                $second->rollBack();
            }

            $first->commit();
            DB::beginTransaction();

            try {
                app(PromotionService::class)->calculate(
                    customerProfileId: $profileId,
                    items: [[
                        'product_id' => $productId,
                        'quantity' => 1,
                        'unit_price_cents' => 10000,
                    ]],
                    codes: ['LIMITONE'],
                    deliveryFeeCents: 5000,
                    lockPromotions: true,
                );
                $this->fail('The successful redemption did not consume the total usage limit.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('promotion_codes', $exception->errors());
            } finally {
                DB::rollBack();
            }

            $this->assertSame(1, $first->table('promotion_usages')
                ->where('promotion_id', $promotionId)
                ->count());
        } finally {
            DB::setDefaultConnection('pgsql');
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
            if ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
            DB::purge('promotion_concurrency');
        }
    }

    private function createFixtures(): array
    {
        $now = now();
        $customerUserId = DB::table('users')->insertGetId([
            'name' => 'Promotion customer',
            'email' => 'promotion-customer-'.uniqid().'@example.com',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $profileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $customerUserId,
            'full_name' => 'Promotion customer',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $managerUserId = DB::table('users')->insertGetId([
            'name' => 'Promotion manager',
            'email' => 'promotion-manager-'.uniqid().'@example.com',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $managerId = DB::table('employees')->insertGetId([
            'user_id' => $managerUserId,
            'employee_number' => 'PROMO-'.uniqid(),
            'full_name' => 'Promotion manager',
            'hired_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'PROMO-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Promotion branch',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Promo Barangay '.uniqid(),
            'code' => null,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $profileId,
            'recipient_full_name' => 'Promotion customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Promotion test address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'PROMO-'.strtoupper(bin2hex(random_bytes(5))),
            'customer_profile_id' => $profileId,
            'assigned_location_id' => $locationId,
            'customer_address_id' => $addressId,
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
            'subtotal_snapshot' => '100.00',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '50.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '150.00',
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $productId = DB::table('products')->insertGetId([
            'sku' => 'PROMO-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Promotion item',
            'base_price' => '100.00',
            'is_active' => true,
            'is_available' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $promotionId = DB::table('promotions')->insertGetId([
            'code' => 'LIMITONE',
            'name' => 'Limited promotion',
            'type' => 'product',
            'discount_type' => 'percentage',
            'discount_value' => '10.00',
            'maximum_discount' => '50.00',
            'minimum_eligible_subtotal' => '0.00',
            'total_usage_limit' => 1,
            'per_customer_usage_limit' => null,
            'customer_scope' => 'all',
            'starts_at' => $now->copy()->subDay(),
            'ends_at' => $now->copy()->addDay(),
            'is_active' => true,
            'online_only' => true,
            'created_by_employee_id' => $managerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('promotion_products')->insert([
            'promotion_id' => $promotionId,
            'product_id' => $productId,
        ]);

        return [$profileId, $productId, $promotionId, $orderId];
    }
}
