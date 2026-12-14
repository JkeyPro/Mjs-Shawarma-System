<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class CustomerStorefrontTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['config']->set(
            'app.key',
            'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        );
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);
    }

    public function test_customer_can_register_sign_in_load_profile_and_sign_out(): void
    {
        $this->postJson('/api/auth/register', [
            'full_name' => 'Storefront Customer',
            'mobile_number' => '09171234567',
            'email' => '  SHOPPER@EXAMPLE.COM ',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertCreated()
            ->assertJsonPath('user.email', 'shopper@example.com')
            ->assertJsonPath('user.customer_profile.full_name', 'Storefront Customer');

        $this->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('user.email', 'shopper@example.com');

        $this->putJson('/api/account/profile', [
            'full_name' => 'Updated Shopper',
            'mobile_number' => '09179876543',
        ])->assertOk()->assertJsonPath('profile.full_name', 'Updated Shopper');

        $this->postJson('/api/auth/logout')->assertOk();
        $this->assertGuest();

        $this->postJson('/api/auth/login', [
            'email' => 'SHOPPER@EXAMPLE.COM',
            'password' => 'correct-horse-battery',
        ])->assertOk()->assertJsonPath('user.email', 'shopper@example.com');
    }

    public function test_catalog_exposes_only_active_available_products_and_supports_search(): void
    {
        $category = ProductCategory::create([
            'name' => 'Wraps',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $available = Product::create([
            'sku' => 'PUBLIC-WRAP',
            'name' => 'Chicken Wrap',
            'description' => 'Grilled chicken',
            'base_price' => '149.50',
            'category_id' => $category->id,
            'is_active' => true,
            'is_available' => true,
        ]);
        Product::create([
            'sku' => 'HIDDEN-WRAP',
            'name' => 'Hidden Wrap',
            'description' => null,
            'base_price' => '100.00',
            'category_id' => $category->id,
            'is_active' => true,
            'is_available' => false,
        ]);

        $this->getJson('/api/products?search=chicken&per_page=6')
            ->assertOk()
            ->assertJsonPath('products.data.0.id', $available->id)
            ->assertJsonPath('products.data.0.category.name', 'Wraps')
            ->assertJsonCount(1, 'products.data');

        $this->getJson('/api/products/'.$available->id)->assertOk()
            ->assertJsonPath('product.base_price', '149.50');
        $this->getJson('/api/products/categories')->assertOk()
            ->assertJsonPath('categories.0.name', 'Wraps');
    }

    public function test_delivery_barangay_list_includes_all_23_active_tagum_city_barangays(): void
    {
        $this->getJson('/api/delivery/barangays')
            ->assertOk()
            ->assertJsonCount(23, 'barangays')
            ->assertJsonFragment(['name' => 'Apokon'])
            ->assertJsonFragment(['name' => 'Magugpo Poblacion'])
            ->assertJsonFragment(['name' => 'Visayan Village']);
    }

    public function test_adding_a_product_increments_the_persistent_cart_without_reserving_stock(): void
    {
        $customer = $this->createCustomer('cart-shopper@example.com');
        $product = Product::create([
            'sku' => 'CART-WRAP',
            'name' => 'Cart Wrap',
            'description' => null,
            'base_price' => '99.00',
            'is_active' => true,
            'is_available' => true,
        ]);

        $this->actingAs($customer['user'])
            ->postJson('/api/cart/items', ['product_id' => $product->id, 'quantity' => 1])
            ->assertCreated();
        $this->postJson('/api/cart/items', ['product_id' => $product->id, 'quantity' => 1])
            ->assertOk();

        $this->assertDatabaseHas('cart_items', [
            'cart_id' => DB::table('carts')->where('customer_profile_id', $customer['profile_id'])->value('id'),
            'product_id' => $product->id,
            'quantity' => 2,
        ]);
        $this->assertDatabaseCount('inventory_reservations', 0);
    }

    public function test_customer_order_history_detail_and_reorder_are_scoped_to_its_owner(): void
    {
        $owner = $this->createCustomer('owner@example.com');
        $other = $this->createCustomer('other@example.com');
        $locationId = (int) DB::table('locations')->insertGetId([
            'location_code' => 'CUSTOMER-ORDER-BRANCH',
            'name' => 'Customer Order Branch',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'routing_coordinates_confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $barangayId = (int) DB::table('barangays')->insertGetId([
            'name' => 'Customer Order Barangay',
            'code' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $addressId = (int) DB::table('customer_addresses')->insertGetId([
            'customer_profile_id' => $owner['profile_id'],
            'label' => 'Home',
            'recipient_full_name' => 'Order Owner',
            'recipient_mobile_number' => '09170000000',
            'full_address' => '1 Shawarma Street',
            'barangay_id' => $barangayId,
            'landmark' => null,
            'delivery_instructions' => null,
            'latitude' => '14.000000',
            'longitude' => '121.000000',
            'map_pin_confirmed_at' => now(),
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderId = (int) DB::table('orders')->insertGetId([
            'order_number' => 'ORD-STOREFRONT-001',
            'customer_profile_id' => $owner['profile_id'],
            'assigned_location_id' => $locationId,
            'assigned_mobile_cart_id' => null,
            'customer_address_id' => $addressId,
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
            'subtotal_snapshot' => '100.00',
            'product_discount_snapshot' => '0.00',
            'delivery_fee_snapshot' => '0.00',
            'free_delivery_discount_snapshot' => '0.00',
            'final_total_snapshot' => '100.00',
            'gcash_deadline_at' => null,
            'submitted_at' => now(),
            'completed_at' => null,
            'cancelled_at' => null,
            'expired_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $products = collect([
            ['sku' => 'REORDER-WRAP-1', 'name' => 'Reorder Wrap 1'],
            ['sku' => 'REORDER-WRAP-2', 'name' => 'Reorder Wrap 2'],
            ['sku' => 'REORDER-WRAP-3', 'name' => 'Reorder Wrap 3'],
        ])->map(fn (array $attributes): Product => Product::create([
            ...$attributes,
            'description' => null,
            'base_price' => '100.00',
            'is_active' => true,
            'is_available' => true,
        ]));
        DB::table('order_items')->insert($products->map(fn (Product $product, int $index): array => [
            'order_id' => $orderId,
            'product_id' => $product->id,
            'product_name_snapshot' => $product->name,
            'unit_price_snapshot' => '100.00',
            'quantity' => $index + 1,
            'line_total_snapshot' => (string) (($index + 1) * 100).'.00',
        ])->all());
        $cartId = (int) DB::table('carts')->insertGetId([
            'customer_profile_id' => $owner['profile_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('cart_items')->insert([
            [
                'cart_id' => $cartId,
                'product_id' => $products[0]->id,
                'quantity' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'cart_id' => $cartId,
                'product_id' => $products[1]->id,
                'quantity' => 4,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->actingAs($owner['user']);
        $this->getJson('/api/orders')->assertOk()
            ->assertJsonPath('orders.data.0.id', $orderId);
        $this->getJson('/api/orders/'.$orderId)->assertOk()
            ->assertJsonPath('order.order_number', 'ORD-STOREFRONT-001');
        $this->actingAs($other['user']);
        $this->getJson('/api/orders/'.$orderId)->assertNotFound();
        $this->postJson('/api/orders/'.$orderId.'/reorder')->assertNotFound();

        $cartItemSelects = 0;
        DB::listen(static function (QueryExecuted $query) use (&$cartItemSelects): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'select')
                && str_contains(strtolower($query->sql), 'cart_items')) {
                $cartItemSelects++;
            }
        });

        $this->actingAs($owner['user'])
            ->postJson('/api/orders/'.$orderId.'/reorder')
            ->assertOk()
            ->assertJsonPath('cart_id', $cartId);

        $this->assertSame(1, $cartItemSelects);
        $this->assertDatabaseHas('cart_items', [
            'cart_id' => $cartId,
            'product_id' => $products[0]->id,
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('cart_items', [
            'cart_id' => $cartId,
            'product_id' => $products[1]->id,
            'quantity' => 6,
        ]);
        $this->assertDatabaseHas('cart_items', [
            'cart_id' => $cartId,
            'product_id' => $products[2]->id,
            'quantity' => 3,
        ]);
    }

    private function createCustomer(string $email): array
    {
        $user = User::create([
            'name' => 'Storefront Customer',
            'email' => $email,
            'password' => 'correct-horse-battery',
        ]);
        $profileId = (int) DB::table('customer_profiles')->insertGetId([
            'user_id' => $user->id,
            'full_name' => 'Storefront Customer',
            'mobile_number' => '09170000000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['user' => $user, 'profile_id' => $profileId];
    }
}
