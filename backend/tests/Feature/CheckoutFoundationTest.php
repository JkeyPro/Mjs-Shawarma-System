<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\OrderLifecycleService;
use App\Services\Routing\LocationRoutingResult;
use App\Services\Routing\RoutingProvider;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class CheckoutFoundationTest extends TestCase
{
    use RefreshDatabase;

    private const TIMESTAMP = '2026-11-30 08:00:00+00:00';

    public function test_checkout_quote_returns_server_calculated_totals_without_reserving_inventory(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-quote@example.com');
        $locationId = $this->createLocation('CHECKOUT-QUOTE-BRANCH', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('QUOTE-RICE');
        $productId = $this->createProduct('QUOTE-SHAW', '199.99');
        $this->createRecipe($productId, $ingredientId, '125.500000');
        $this->createBalance($accountId, $ingredientId, '500.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 2,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $this->bindSuccessfulRoutingProvider();

        $this->actingAs($user)
            ->postJson('/api/checkout/quote', ['address_id' => $addressId])
            ->assertOk()
            ->assertJsonPath('quote.food_subtotal', '399.98')
            ->assertJsonPath('quote.delivery_fee', '75.00')
            ->assertJsonPath('quote.final_total', '474.98')
            ->assertJsonPath('quote.can_submit', true);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'reserved_quantity' => '0.000000',
        ]);
    }

    public function test_checkout_quote_uses_static_barangay_origin_when_address_has_no_pin(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-approximate@example.com');
        $locationId = $this->createLocation('CHECKOUT-APPROXIMATE-BRANCH', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('APPROXIMATE-RICE');
        $productId = $this->createProduct('APPROXIMATE-SHAW', '199.99');
        $this->createRecipe($productId, $ingredientId, '125.500000');
        $this->createBalance($accountId, $ingredientId, '500.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        DB::table('barangays')->where('id', DB::table('customer_addresses')->where('id', $addressId)->value('barangay_id'))->update([
            'name' => 'Visayan Village',
            'code' => '1102319022',
        ]);
        DB::table('customer_addresses')->where('id', $addressId)->update([
            'latitude' => null,
            'longitude' => null,
            'map_pin_confirmed_at' => null,
        ]);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $this->bindSuccessfulRoutingProvider();

        $this->actingAs($user)
            ->postJson('/api/checkout/quote', ['address_id' => $addressId])
            ->assertOk()
            ->assertJsonPath('quote.distance_basis', 'barangay_representative')
            ->assertJsonPath('quote.distance_is_approximate', true)
            ->assertJsonPath('quote.eligible_locations.0.distance_is_approximate', true)
            ->assertJsonPath('quote.can_submit', true);
    }

    public function test_successful_cod_checkout_creates_immutable_order_and_reservation(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-cod@example.com');
        $locationId = $this->createLocation('CHECKOUT-BRANCH-001', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('CHECKOUT-RICE');
        $productId = $this->createProduct('CHECKOUT-SHAW', '199.99');
        $this->createRecipe($productId, $ingredientId, '125.500000');
        $this->createBalance($accountId, $ingredientId, '500.000000', '0.000000');

        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 2,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $this->app->instance(RoutingProvider::class, new class implements RoutingProvider
        {
            public function geocode(string $text): ?array
            {
                return [];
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
                        distanceMeters: 2500.0,
                    ),
                ];
            }
        });

        $this->actingAs($user);
        $response = $this->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'cod',
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('orders', [
            'customer_profile_id' => $profileId,
            'assigned_location_id' => $locationId,
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
            'subtotal_snapshot' => '399.98',
            'delivery_fee_snapshot' => '75.00',
            'final_total_snapshot' => '474.98',
        ]);
        $this->assertDatabaseHas('payments', [
            'method' => 'cod',
            'status' => 'unpaid',
            'original_amount' => '474.98',
        ]);
        $orderId = (int) DB::table('orders')->where('customer_profile_id', $profileId)->value('id');
        $this->assertDatabaseHas('order_delivery_address_snapshots', [
            'order_id' => $orderId,
            'recipient_name' => 'Checkout Customer',
            'contact_number' => '09170000000',
            'full_address' => '123 Checkout Street',
            'barangay_name' => DB::table('barangays')->where('id', DB::table('customer_addresses')->where('id', $addressId)->value('barangay_id'))->value('name'),
            'city' => 'Tagum City',
            'province' => 'Davao del Norte',
        ]);
        DB::table('customer_addresses')->where('id', $addressId)->update([
            'full_address' => 'Updated address after checkout',
            'recipient_mobile_number' => '09999999999',
        ]);
        $this->assertDatabaseHas('order_delivery_address_snapshots', [
            'order_id' => $orderId,
            'full_address' => '123 Checkout Street',
            'contact_number' => '09170000000',
        ]);
        $this->actingAs($user)
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('orders.data.0.delivery_address_snapshot.full_address', '123 Checkout Street');
        $this->assertDatabaseHas('inventory_reservations', [
            'location_id' => $locationId,
            'ingredient_id' => $ingredientId,
            'status' => 'active',
        ]);

        $this->assertDatabaseConstraintFailure(
            fn () => DB::table('orders')->where('id', $orderId)->update([
                'final_total_snapshot' => '0.00',
            ]),
        );
        $this->assertDatabaseConstraintFailure(
            fn () => DB::table('order_items')->where('order_id', $orderId)->update([
                'product_name_snapshot' => 'Changed historical name',
            ]),
        );
    }

    public function test_checkout_rejects_an_inventory_account_deactivated_before_submission_without_reserving(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-account-inactive@example.com');
        $locationId = $this->createLocation('CHECKOUT-ACCOUNT-INACTIVE', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('ACCOUNT-INACTIVE-RICE');
        $productId = $this->createProduct('ACCOUNT-INACTIVE-SHAW', '199.99');
        $this->createRecipe($productId, $ingredientId, '1.000000');
        $this->createBalance($accountId, $ingredientId, '10.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        DB::table('inventory_accounts')->where('id', $accountId)->update(['is_active' => false]);
        $this->bindSuccessfulRoutingProvider();

        $this->actingAs($user)
            ->postJson('/api/checkout', [
                'address_id' => $addressId,
                'payment_method' => 'cod',
                'selected_inventory_account_id' => $accountId,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'reserved_quantity' => '0.000000',
        ]);
    }

    public function test_checkout_rejects_a_stale_location_selection_after_account_assignment_changes(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-account-reassigned@example.com');
        $originalLocationId = $this->createLocation('CHECKOUT-ACCOUNT-ORIGINAL', 125.807000, 7.447000);
        $newLocationId = $this->createLocation('CHECKOUT-ACCOUNT-NEW', 125.808000, 7.448000);
        $accountId = $this->createBranchInventoryAccount($originalLocationId);
        $ingredientId = $this->createIngredient('ACCOUNT-REASSIGNED-RICE');
        $productId = $this->createProduct('ACCOUNT-REASSIGNED-SHAW', '199.99');
        $this->createRecipe($productId, $ingredientId, '1.000000');
        $this->createBalance($accountId, $ingredientId, '10.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        DB::table('inventory_accounts')->where('id', $accountId)->update(['location_id' => $newLocationId]);
        $this->bindSuccessfulRoutingProvider();

        $this->actingAs($user)
            ->postJson('/api/checkout', [
                'address_id' => $addressId,
                'payment_method' => 'cod',
                'selected_location_id' => $originalLocationId,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'reserved_quantity' => '0.000000',
        ]);
    }

    public function test_checkout_rejects_a_mobile_cart_after_its_deployment_becomes_inactive(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-mobile-deployment-inactive@example.com');
        $deploymentLocationId = $this->createLocation('CHECKOUT-MOBILE-DEPLOYMENT', 125.807000, 7.447000);
        $mobileCartId = $this->createMobileCart('CHECKOUT-MOBILE-CART');
        $accountId = (int) DB::table('inventory_accounts')->insertGetId([
            'location_id' => null,
            'mobile_cart_id' => $mobileCartId,
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $deploymentId = DB::table('cart_deployments')->insertGetId([
            'mobile_cart_id' => $mobileCartId,
            'location_id' => $deploymentLocationId,
            'status' => 'planned',
            'scheduled_start_at' => '2026-11-30 07:00:00+00:00',
            'scheduled_end_at' => '2026-11-30 23:00:00+00:00',
            'started_at' => null,
            'closed_at' => null,
            'cancelled_at' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        DB::table('cart_deployments')->where('id', $deploymentId)->update([
            'status' => 'active',
            'started_at' => '2026-11-30 07:00:00+00:00',
        ]);
        $ingredientId = $this->createIngredient('MOBILE-INACTIVE-RICE');
        $productId = $this->createProduct('MOBILE-INACTIVE-SHAW', '199.99');
        $this->createRecipe($productId, $ingredientId, '1.000000');
        $this->createBalance($accountId, $ingredientId, '10.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        DB::table('cart_deployments')->where('id', $deploymentId)->update([
            'status' => 'closed',
            'closed_at' => self::TIMESTAMP,
        ]);
        $this->bindSuccessfulRoutingProvider();

        $this->actingAs($user)
            ->postJson('/api/checkout', [
                'address_id' => $addressId,
                'payment_method' => 'cod',
                'selected_inventory_account_id' => $accountId,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'reserved_quantity' => '0.000000',
        ]);
    }

    public function test_saved_address_uses_customer_profile_name_and_cannot_be_changed_by_another_customer(): void
    {
        [$profileId, $owner] = $this->createCustomer('checkout-address-owner@example.com');
        $existingAddressId = $this->createConfirmedAddress($profileId);
        $existingAddress = DB::table('customer_addresses')->where('id', $existingAddressId)->first();

        $response = $this->actingAs($owner)->postJson('/api/addresses', [
            'label' => 'Work',
            'recipient_mobile_number' => '09175551234',
            'full_address' => 'Unit 5, Sample Road, Purok 2',
            'barangay_id' => $existingAddress->barangay_id,
            'landmark' => 'Near the public market',
            'delivery_instructions' => 'Call on arrival',
            'latitude' => '7.435000',
            'longitude' => '125.800100',
            'map_pin_confirmed' => true,
            'is_default' => true,
        ])->assertCreated();

        $addressId = (int) $response->json('address.id');
        $this->assertDatabaseHas('customer_addresses', [
            'id' => $addressId,
            'customer_profile_id' => $profileId,
            'recipient_full_name' => 'Checkout Customer',
            'full_address' => 'Unit 5, Sample Road, Purok 2',
            'is_default' => true,
        ]);

        [, $anotherCustomer] = $this->createCustomer('checkout-address-other@example.com');
        $this->actingAs($anotherCustomer)
            ->putJson('/api/addresses/'.$addressId, [
                'recipient_mobile_number' => '09170000000',
                'full_address' => 'Unauthorized change',
                'barangay_id' => $existingAddress->barangay_id,
                'latitude' => '7.435000',
                'longitude' => '125.800100',
                'map_pin_confirmed' => true,
            ])
            ->assertNotFound();
    }

    public function test_insufficient_inventory_creates_no_order_or_reservation(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-insufficient@example.com');
        $locationId = $this->createLocation('CHECKOUT-BRANCH-002', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('LOW-RICE');
        $productId = $this->createProduct('LOW-SHAW', '120.00');
        $this->createRecipe($productId, $ingredientId, '10.000000');
        $this->createBalance($accountId, $ingredientId, '5.000000', '0.000000');

        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $this->app->instance(RoutingProvider::class, new class implements RoutingProvider
        {
            public function geocode(string $text): ?array
            {
                return [];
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
                        distanceMeters: 1000.0,
                    ),
                ];
            }
        });

        $this->actingAs($user);
        $response = $this->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'cod',
        ]);

        $response->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
    }

    public function test_routing_failure_prevents_checkout_without_manager_override(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-routing@example.com');
        $locationId = $this->createLocation('CHECKOUT-BRANCH-003', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('ROUTE-RICE');
        $productId = $this->createProduct('ROUTE-SHAW', '100.00');
        $this->createRecipe($productId, $ingredientId, '10.000000');
        $this->createBalance($accountId, $ingredientId, '50.000000', '0.000000');

        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->app->instance(RoutingProvider::class, new class implements RoutingProvider
        {
            public function geocode(string $text): ?array
            {
                return [];
            }

            public function motorcycleDistances(
                float $originLongitude,
                float $originLatitude,
                array $destinations,
            ): array {
                throw new RuntimeException('Routing unavailable');
            }
        });

        $this->actingAs($user);
        $response = $this->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'cod',
        ]);

        $response->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_routing_connection_timeout_prevents_checkout_without_partial_reservations(): void
    {
        config([
            'justrouting.base_url' => 'https://api.justrouting.tech',
            'justrouting.api_key' => 'test-only-key',
        ]);
        Http::fake([
            'api.justrouting.tech/table/*' => Http::failedConnection(
                'cURL error 28: Operation timed out after 10000 milliseconds'
            ),
        ]);

        [$profileId, $user] = $this->createCustomer('checkout-routing-timeout@example.com');
        $locationId = $this->createLocation('CHECKOUT-BRANCH-TIMEOUT', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('ROUTE-TIMEOUT-RICE');
        $productId = $this->createProduct('ROUTE-TIMEOUT-SHAW', '100.00');
        $this->createRecipe($productId, $ingredientId, '10.000000');
        $this->createBalance($accountId, $ingredientId, '50.000000', '0.000000');

        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $response = $this->actingAs($user)->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'cod',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('location');
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/table/v1/motorcycle/'));
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('inventory_transactions', 0);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'reserved_quantity' => '0.000000',
        ]);
    }

    public function test_gcash_checkout_initializes_pending_payment_without_approval(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-gcash@example.com');
        DB::table('app_settings')
            ->where('key', 'gcash_payment_deadline_minutes')
            ->update(['value' => '30', 'updated_at' => self::TIMESTAMP]);
        $locationId = $this->createLocation('CHECKOUT-BRANCH-004', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('GCASH-RICE');
        $productId = $this->createProduct('GCASH-SHAW', '99.99');
        $this->createRecipe($productId, $ingredientId, '10.000000');
        $this->createBalance($accountId, $ingredientId, '100.000000', '0.000000');

        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->app->instance(RoutingProvider::class, new class implements RoutingProvider
        {
            public function geocode(string $text): ?array
            {
                return [];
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
                        distanceMeters: 1000.0,
                    ),
                ];
            }
        });

        $this->actingAs($user);
        $this->getJson('/api/payment-instructions/gcash')
            ->assertOk()
            ->assertJsonPath('configured', false);
        $this->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'gcash',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');
        $this->configureGcashAccount();
        $this->getJson('/api/payment-instructions/gcash')
            ->assertOk()
            ->assertJsonPath('configured', true)
            ->assertJsonPath('display_name', 'MJ Shawarma')
            ->assertJsonPath('mobile_number', '09171234567');

        $response = $this->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'gcash',
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('orders', [
            'customer_profile_id' => $profileId,
            'status' => 'pending_payment',
            'payment_status' => 'pending_verification',
        ]);
        $this->assertDatabaseHas('payments', [
            'method' => 'gcash',
            'status' => 'pending_verification',
        ]);
        $this->assertNotNull(DB::table('orders')->where('customer_profile_id', $profileId)->value('gcash_deadline_at'));
    }

    public function test_checkout_uses_full_food_subtotal_and_delivery_fee_without_discounts(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-standard-price@example.com');
        $locationId = $this->createLocation('CHECKOUT-STANDARD-001', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('STANDARD-RICE');
        $productId = $this->createProduct('STANDARD-SHAW', '199.99');
        $this->createRecipe($productId, $ingredientId, '10.000000');
        $this->createBalance($accountId, $ingredientId, '100.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 2,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->app->instance(RoutingProvider::class, new class implements RoutingProvider
        {
            public function geocode(string $text): ?array
            {
                return [];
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
                        distanceMeters: 1000.0,
                    ),
                ];
            }
        });

        $this->actingAs($user);
        $response = $this->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'cod',
        ]);

        $response->assertCreated()
            ->assertJsonPath('order.delivery_fee', '75.00')
            ->assertJsonPath('order.final_total', '474.98');
        $orderId = (int) $response->json('order.order_id');
        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'subtotal_snapshot' => '399.98',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '75.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '474.98',
        ]);
    }

    public function test_customer_cancellation_preserves_attempt_and_releases_gcash_reservation(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-cancel@example.com');
        DB::table('app_settings')
            ->where('key', 'gcash_payment_deadline_minutes')
            ->update(['value' => '30', 'updated_at' => self::TIMESTAMP]);
        $this->configureGcashAccount();
        $locationId = $this->createLocation('CHECKOUT-CANCEL-001', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('CANCEL-RICE');
        $productId = $this->createProduct('CANCEL-SHAW', '100.00');
        $this->createRecipe($productId, $ingredientId, '10.000000');
        $this->createBalance($accountId, $ingredientId, '50.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $this->bindSuccessfulRoutingProvider();

        $this->actingAs($user);
        $checkout = $this->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'gcash',
        ])->assertCreated();
        $orderId = (int) $checkout->json('order.order_id');
        Storage::fake('local');
        $attempt = $this->submitGcashAttempt($orderId, 'CANCEL-REFERENCE-001')
            ->assertCreated();
        $attemptId = (int) $attempt->json('payment_attempt_id');
        $metadata = json_decode(
            (string) DB::table('payment_attempts')->where('id', $attemptId)->value('evidence_metadata'),
            true,
        );
        $this->assertSame('local', $metadata['disk']);
        $this->assertTrue(Storage::disk('local')->exists($metadata['path']));
        $this->get("/api/payment-attempts/{$attemptId}/evidence")->assertOk();
        $this->submitGcashAttempt($orderId, 'CANCEL-REFERENCE-001')->assertUnprocessable();
        $this->assertCount(1, Storage::disk('local')->allFiles("gcash-evidence/{$orderId}"));
        [, $otherUser] = $this->createCustomer('checkout-evidence-owner@example.com');
        $this->actingAs($otherUser)
            ->get("/api/payment-attempts/{$attemptId}/evidence")
            ->assertForbidden();
        $this->actingAs($user);
        $this->assertDatabaseConstraintFailure(
            fn () => DB::table('payment_attempts')->where('id', $attemptId)->update([
                'evidence_metadata' => 'tampered evidence',
            ]),
        );

        $this->postJson("/api/orders/{$orderId}/cancel")
            ->assertOk()
            ->assertJsonPath('order.order_status', 'cancelled');

        $this->assertDatabaseHas('payment_attempts', [
            'id' => $attemptId,
            'status' => 'cancelled',
            'gcash_reference' => 'CANCEL-REFERENCE-001',
        ]);
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $orderId,
            'status' => 'released',
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '50.000000',
            'reserved_quantity' => '0.000000',
        ]);
        $this->assertDatabaseHas('notifications', [
            'order_id' => $orderId,
            'type' => 'order_cancelled',
            'recipient_user_id' => $user->id,
        ]);

        $managerEmployeeId = DB::table('employees')
            ->join('employee_roles', 'employee_roles.employee_id', '=', 'employees.id')
            ->join('roles', 'roles.id', '=', 'employee_roles.role_id')
            ->where('roles.name', 'manager')
            ->value('employees.id');
        $managerUserId = DB::table('employees')->where('id', $managerEmployeeId)->value('user_id');
        $this->actingAs(User::findOrFail($managerUserId))
            ->postJson("/api/payment-attempts/{$attemptId}/approve")
            ->assertUnprocessable();
    }

    public function test_gc_cash_expiration_releases_reservation_and_cancels_pending_attempt(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-expire@example.com');
        DB::table('app_settings')
            ->where('key', 'gcash_payment_deadline_minutes')
            ->update(['value' => '30', 'updated_at' => self::TIMESTAMP]);
        $this->configureGcashAccount();
        $locationId = $this->createLocation('CHECKOUT-EXPIRE-001', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('EXPIRE-RICE');
        $productId = $this->createProduct('EXPIRE-SHAW', '100.00');
        $this->createRecipe($productId, $ingredientId, '10.000000');
        $this->createBalance($accountId, $ingredientId, '50.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $this->bindSuccessfulRoutingProvider();

        $this->actingAs($user);
        $checkout = $this->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'gcash',
        ])->assertCreated();
        $orderId = (int) $checkout->json('order.order_id');
        Storage::fake('local');
        $attempt = $this->submitGcashAttempt($orderId, 'EXPIRE-REFERENCE-001')
            ->assertCreated();
        $attemptId = (int) $attempt->json('payment_attempt_id');
        Carbon::setTestNow(now()->addMinutes(31));
        try {
            $this->assertSame(1, app(OrderLifecycleService::class)->expirePendingGcashOrders());
            $this->assertDatabaseHas('orders', [
                'id' => $orderId,
                'status' => 'expired',
                'payment_status' => 'cancelled',
            ]);
            $this->assertDatabaseHas('payment_attempts', [
                'id' => $attemptId,
                'status' => 'cancelled',
            ]);
            $this->assertDatabaseHas('inventory_reservations', [
                'order_id' => $orderId,
                'status' => 'released',
            ]);
            $this->assertDatabaseHas('notifications', [
                'order_id' => $orderId,
                'type' => 'order_expired',
            ]);
            $this->assertSame(0, app(OrderLifecycleService::class)->expirePendingGcashOrders());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_preparation_start_commits_reserved_ingredients(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-prepare@example.com');
        $locationId = $this->createLocation('CHECKOUT-PREPARE-001', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('PREPARE-RICE');
        $productId = $this->createProduct('PREPARE-SHAW', '100.00');
        $this->createRecipe($productId, $ingredientId, '10.000000');
        $this->createBalance($accountId, $ingredientId, '50.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $this->bindSuccessfulRoutingProvider();

        $checkout = $this->actingAs($user)->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'cod',
        ])->assertCreated();
        $orderId = (int) $checkout->json('order.order_id');
        $managerEmployeeId = $this->createManager();
        $managerUserId = DB::table('employees')->where('id', $managerEmployeeId)->value('user_id');
        $managerUser = User::findOrFail($managerUserId);

        $this->actingAs($managerUser)
            ->patchJson("/api/orders/{$orderId}/status", ['status' => 'preparing'])
            ->assertOk()
            ->assertJsonPath('order.order_status', 'preparing');

        $this->assertDatabaseHas('inventory_balances', [
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '40.000000',
            'reserved_quantity' => '0.000000',
        ]);
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $orderId,
            'status' => 'committed',
        ]);
    }

    public function test_manager_cancellation_of_paid_gcash_does_not_issue_an_automatic_refund(): void
    {
        [$profileId, $user] = $this->createCustomer('checkout-manager-cancel@example.com');
        DB::table('app_settings')
            ->where('key', 'gcash_payment_deadline_minutes')
            ->update(['value' => '30', 'updated_at' => self::TIMESTAMP]);
        $this->configureGcashAccount();
        $locationId = $this->createLocation('CHECKOUT-MANAGER-CANCEL-001', 125.807000, 7.447000);
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('MANAGER-CANCEL-RICE');
        $productId = $this->createProduct('MANAGER-CANCEL-SHAW', '100.00');
        $this->createRecipe($productId, $ingredientId, '10.000000');
        $this->createBalance($accountId, $ingredientId, '50.000000', '0.000000');
        $addressId = $this->createConfirmedAddress($profileId);
        $cartId = $this->createCart($profileId);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $this->bindSuccessfulRoutingProvider();

        $checkout = $this->actingAs($user)->postJson('/api/checkout', [
            'address_id' => $addressId,
            'payment_method' => 'gcash',
        ])->assertCreated();
        $orderId = (int) $checkout->json('order.order_id');
        Storage::fake('local');
        $attempt = $this->submitGcashAttempt($orderId, 'MANAGER-CANCEL-REFERENCE-001')
            ->assertCreated();
        $attemptId = (int) $attempt->json('payment_attempt_id');
        $managerEmployeeId = $this->createManager();
        $managerUserId = DB::table('employees')->where('id', $managerEmployeeId)->value('user_id');

        $this->actingAs(User::findOrFail($managerUserId))
            ->postJson("/api/payment-attempts/{$attemptId}/approve")
            ->assertOk()
            ->assertJsonPath('order_status', 'confirmed');
        $this->postJson("/api/manager/orders/{$orderId}/cancel", [
            'reason' => 'Customer requested cancellation after payment approval',
        ])->assertOk()
            ->assertJsonPath('order.order_status', 'cancelled')
            ->assertJsonPath('order.payment_status', 'paid');

        $this->assertDatabaseHas('payments', [
            'order_id' => $orderId,
            'status' => 'paid',
            'remaining_refundable_amount' => '175.00',
        ]);
        $this->assertDatabaseHas('inventory_reservations', [
            'order_id' => $orderId,
            'status' => 'released',
        ]);
        $this->assertDatabaseCount('refunds', 0);
    }

    private function bindSuccessfulRoutingProvider(): void
    {
        $this->app->instance(RoutingProvider::class, new class implements RoutingProvider
        {
            public function geocode(string $text): ?array
            {
                return [];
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
                        distanceMeters: 1000.0,
                    ),
                ];
            }
        });
    }

    private function assertDatabaseConstraintFailure(callable $operation): void
    {
        try {
            DB::transaction($operation);
            $this->fail('The PostgreSQL history guard unexpectedly allowed an update.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) ($exception->errorInfo[0] ?? $exception->getCode()));
        }
    }

    private function createCustomer(string $email): array
    {
        $userId = DB::table('users')->insertGetId([
            'name' => $email,
            'email' => $email,
            'email_verified_at' => null,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'remember_token' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $profileId = DB::table('customer_profiles')->insertGetId([
            'user_id' => $userId,
            'full_name' => 'Checkout Customer',
            'mobile_number' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        return [$profileId, User::findOrFail($userId)];
    }

    private function createConfirmedAddress(int $profileId): int
    {
        $barangayId = (int) DB::table('barangays')
            ->where('code', '1102319022')
            ->value('id');
        $managerId = $this->createManager();
        $zoneId = DB::table('delivery_zones')->insertGetId([
            'name' => 'Checkout Zone '.uniqid(),
            'fixed_delivery_fee' => '75.00',
            'is_active' => true,
            'created_by_employee_id' => $managerId,
            'updated_by_employee_id' => $managerId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        DB::table('delivery_zone_barangays')->insert([
            'delivery_zone_id' => $zoneId,
            'barangay_id' => $barangayId,
            'assigned_by_employee_id' => $managerId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        return (int) DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $profileId,
            'label' => 'Home',
            'recipient_full_name' => 'Checkout Customer',
            'recipient_mobile_number' => '09170000000',
            'full_address' => '123 Checkout Street',
            'barangay_id' => $barangayId,
            'landmark' => null,
            'delivery_instructions' => null,
            'latitude' => '7.435000',
            'longitude' => '125.800100',
            'map_pin_confirmed_at' => self::TIMESTAMP,
            'is_default' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createManager(): int
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Checkout Manager',
            'email' => 'checkout-manager-'.uniqid().'@example.com',
            'email_verified_at' => null,
            'password' => password_hash('password', PASSWORD_BCRYPT),
            'remember_token' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $managerId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => 'MGR-'.uniqid(),
            'full_name' => 'Checkout Manager',
            'mobile_number' => null,
            'hired_at' => self::TIMESTAMP,
            'terminated_at' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $roleId = DB::table('roles')->where('name', 'manager')->value('id');
        DB::table('employee_roles')->insert([
            'employee_id' => $managerId,
            'role_id' => $roleId,
        ]);

        return $managerId;
    }

    private function createLocation(string $code, float $lng, float $lat): int
    {
        return (int) DB::table('locations')->insertGetId([
            'location_code' => $code,
            'name' => $code,
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'latitude' => number_format($lat, 6, '.', ''),
            'longitude' => number_format($lng, 6, '.', ''),
            'routing_coordinates_confirmed_at' => self::TIMESTAMP,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createBranchInventoryAccount(int $locationId): int
    {
        return (int) DB::table('inventory_accounts')->insertGetId([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createIngredient(string $code): int
    {
        return (int) DB::table('ingredients')->insertGetId([
            'code' => $code,
            'name' => $code,
            'unit' => 'gram',
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createMobileCart(string $assetCode): int
    {
        return (int) DB::table('mobile_carts')->insertGetId([
            'asset_code' => $assetCode,
            'status' => 'in_service',
            'status_changed_at' => self::TIMESTAMP,
            'retired_at' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createProduct(string $sku, string $price): int
    {
        return (int) DB::table('products')->insertGetId([
            'sku' => $sku,
            'name' => $sku,
            'description' => null,
            'base_price' => $price,
            'is_active' => true,
            'is_available' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createRecipe(int $productId, int $ingredientId, string $quantity): void
    {
        DB::table('product_ingredients')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingredientId,
            'quantity_per_unit' => $quantity,
        ]);
    }

    private function createBalance(int $accountId, int $ingredientId, string $onHand, string $reserved): void
    {
        DB::table('inventory_balances')->insert([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => $onHand,
            'reserved_quantity' => $reserved,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createCart(int $profileId): int
    {
        return (int) DB::table('carts')->insertGetId([
            'customer_profile_id' => $profileId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function submitGcashAttempt(int $orderId, string $reference): TestResponse
    {
        return $this->post("/api/orders/{$orderId}/gcash-attempt", [
            'gcash_reference' => $reference,
            'evidence' => UploadedFile::fake()->createWithContent(
                'proof.png',
                base64_decode(
                    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC',
                    true,
                ),
            ),
        ]);
    }

    private function configureGcashAccount(): void
    {
        DB::table('app_settings')->updateOrInsert(
            ['key' => 'gcash_display_name'],
            ['value' => 'MJ Shawarma', 'updated_at' => self::TIMESTAMP],
        );
        DB::table('app_settings')->updateOrInsert(
            ['key' => 'gcash_mobile_number'],
            ['value' => '09171234567', 'updated_at' => self::TIMESTAMP],
        );
    }
}
