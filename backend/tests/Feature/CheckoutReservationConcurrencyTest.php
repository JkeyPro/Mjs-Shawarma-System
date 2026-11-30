<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\CheckoutService;
use App\Services\Routing\LocationRoutingResult;
use App\Services\Routing\RoutingProvider;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class CheckoutReservationConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_independent_checkout_transactions_cannot_over_reserve_the_same_inventory(): void
    {
        [$firstCustomer, $firstAddressId, $secondCustomer, $secondAddressId] =
            $this->createCheckoutFixtures();
        $inventoryAccountId = (int) DB::table('inventory_accounts')->value('id');
        $ingredientId = (int) DB::table('ingredients')->value('id');

        $this->app->instance(RoutingProvider::class, new class implements RoutingProvider
        {
            public function geocode(string $text): ?array
            {
                return null;
            }

            public function motorcycleDistances(
                float $originLongitude,
                float $originLatitude,
                array $destinations,
            ): array {
                return [
                    new LocationRoutingResult(
                        inventoryAccountId: (int) $destinations[0]['inventory_account_id'],
                        locationId: (int) $destinations[0]['location_id'],
                        mobileCartId: null,
                        distanceMeters: 1200.0,
                    ),
                ];
            }
        });

        config([
            'database.connections.checkout_concurrency' => config('database.connections.pgsql'),
        ]);
        DB::purge('checkout_concurrency');
        $first = DB::connection('pgsql');
        $second = DB::connection('checkout_concurrency');

        try {
            $first->beginTransaction();
            DB::setDefaultConnection('pgsql');
            $firstOrder = app(CheckoutService::class)->checkout(
                $firstCustomer,
                $firstAddressId,
                'cod',
            );

            $second->beginTransaction();
            $second->statement("SET LOCAL lock_timeout = '150ms'");
            DB::setDefaultConnection('checkout_concurrency');

            try {
                app(CheckoutService::class)->checkout(
                    $secondCustomer,
                    $secondAddressId,
                    'cod',
                );
                $this->fail('The second independent checkout bypassed the inventory balance lock.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) ($exception->errorInfo[0] ?? $exception->getCode()));
            } finally {
                $second->rollBack();
            }

            DB::setDefaultConnection('pgsql');
            $first->commit();
            DB::setDefaultConnection('checkout_concurrency');

            try {
                app(CheckoutService::class)->checkout(
                    $secondCustomer,
                    $secondAddressId,
                    'cod',
                );
                $this->fail('The second checkout unexpectedly reserved inventory already committed.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('location', $exception->errors());
            }
        } finally {
            DB::setDefaultConnection('pgsql');
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
            if ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
            DB::purge('checkout_concurrency');
        }

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $firstOrder['order_id'],
            'status' => 'active',
            'reserved_quantity' => '1.000000',
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $inventoryAccountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '1.250000',
            'reserved_quantity' => '1.000000',
        ]);
    }

    private function createCheckoutFixtures(): array
    {
        $now = '2026-03-10 00:00:00+00:00';
        $managerUserId = DB::table('users')->insertGetId([
            'name' => 'Checkout concurrency manager',
            'email' => 'checkout-concurrency-manager@example.test',
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $managerId = DB::table('employees')->insertGetId([
            'user_id' => $managerUserId,
            'employee_number' => 'CHECKOUT-MGR-'.strtoupper(bin2hex(random_bytes(4))),
            'full_name' => 'Checkout Concurrency Manager',
            'hired_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $managerId,
            'role_id' => DB::table('roles')->where('name', 'manager')->value('id'),
        ]);

        $locationId = DB::table('locations')->insertGetId([
            'location_code' => 'CHECKOUT-CONCURRENCY-'.strtoupper(bin2hex(random_bytes(4))),
            'name' => 'Checkout Concurrency Branch',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'routing_coordinates_confirmed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $inventoryAccountId = DB::table('inventory_accounts')->insertGetId([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $ingredientId = DB::table('ingredients')->insertGetId([
            'code' => 'CHECKOUT-CONCURRENCY-INGREDIENT',
            'name' => 'Checkout Concurrency Ingredient',
            'unit' => 'gram',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $productId = DB::table('products')->insertGetId([
            'sku' => 'CHECKOUT-CONCURRENCY-PRODUCT',
            'name' => 'Checkout Concurrency Product',
            'base_price' => '100.00',
            'is_active' => true,
            'is_available' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('product_ingredients')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingredientId,
            'quantity_per_unit' => '1.000000',
        ]);
        DB::table('inventory_balances')->insert([
            'inventory_account_id' => $inventoryAccountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '1.250000',
            'reserved_quantity' => '0.000000',
            'updated_at' => $now,
        ]);

        $barangayId = DB::table('barangays')->insertGetId([
            'name' => 'Checkout Concurrency Barangay',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $zoneId = DB::table('delivery_zones')->insertGetId([
            'name' => 'Checkout Concurrency Zone',
            'fixed_delivery_fee' => '50.00',
            'is_active' => true,
            'created_by_employee_id' => $managerId,
            'updated_by_employee_id' => $managerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('delivery_zone_barangays')->insert([
            'delivery_zone_id' => $zoneId,
            'barangay_id' => $barangayId,
            'assigned_by_employee_id' => $managerId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        [$firstCustomer, $firstAddressId] = $this->createCustomerCart(
            'checkout-concurrency-first@example.test',
            $barangayId,
            $productId,
            $now,
        );
        [$secondCustomer, $secondAddressId] = $this->createCustomerCart(
            'checkout-concurrency-second@example.test',
            $barangayId,
            $productId,
            $now,
        );

        return [
            $firstCustomer,
            $firstAddressId,
            $secondCustomer,
            $secondAddressId,
        ];
    }

    private function createCustomerCart(
        string $email,
        int $barangayId,
        int $productId,
        string $now,
    ): array {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Checkout Concurrency Customer',
            'email' => $email,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $profileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $userId,
            'full_name' => 'Checkout Concurrency Customer',
            'mobile_number' => '09170000000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $profileId,
            'label' => 'Home',
            'recipient_full_name' => 'Checkout Concurrency Customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => 'Concurrency Test Address',
            'barangay_id' => $barangayId,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => $now,
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $cartId = DB::table('carts')->insertGetId([
            'customer_profile_id' => $profileId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            User::query()->findOrFail($userId),
            $addressId,
        ];
    }
}
