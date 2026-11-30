<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CustomerProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class PersistentCartsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const TIMESTAMP = '2026-11-30 07:00:00+00:00';

    public function test_cart_tables_use_bigint_and_timestamptz_columns(): void
    {
        $columns = DB::select(
            <<<'SQL'
            SELECT table_name, column_name, data_type
            FROM information_schema.columns
            WHERE table_schema = 'public'
              AND table_name IN ('carts', 'cart_items')
              AND column_name IN ('id', 'created_at', 'updated_at')
            SQL
        );

        $types = collect($columns)
            ->mapWithKeys(fn (object $column): array => [
                $column->table_name.'.'.$column->column_name => $column->data_type,
            ]);

        foreach (['carts.id', 'cart_items.id'] as $column) {
            $this->assertSame('bigint', $types->get($column));
        }

        foreach ([
            'carts.created_at',
            'carts.updated_at',
            'cart_items.created_at',
            'cart_items.updated_at',
        ] as $column) {
            $this->assertSame('timestamp with time zone', $types->get($column));
        }
    }

    public function test_each_customer_profile_has_one_cart_and_duplicate_cart_is_rejected(): void
    {
        $profileId = $this->createCustomerProfile('cart-owner@example.com');

        $cartId = DB::table('carts')->insertGetId([
            'customer_profile_id' => $profileId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $profile = CustomerProfile::findOrFail($profileId);
        $this->assertSame($cartId, $profile->cart->getKey());

        $this->expectException(QueryException::class);
        DB::table('carts')->insert([
            'customer_profile_id' => $profileId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_cart_item_quantity_is_positive_and_product_is_unique_per_cart(): void
    {
        $profileId = $this->createCustomerProfile('cart-items@example.com');
        $cartId = DB::table('carts')->insertGetId([
            'customer_profile_id' => $profileId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $productId = $this->createProduct('CART-ITEM');

        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 2,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->expectException(QueryException::class);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 3,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_cart_item_rejects_zero_quantity(): void
    {
        $profileId = $this->createCustomerProfile('cart-zero@example.com');
        $cartId = DB::table('carts')->insertGetId([
            'customer_profile_id' => $profileId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $productId = $this->createProduct('CART-ZERO');

        $this->expectException(QueryException::class);
        DB::table('cart_items')->insert([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 0,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_cart_item_relationships_resolve(): void
    {
        $profileId = $this->createCustomerProfile('cart-relations@example.com');
        $cartId = DB::table('carts')->insertGetId([
            'customer_profile_id' => $profileId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $productId = $this->createProduct('CART-REL');
        $itemId = DB::table('cart_items')->insertGetId([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $item = CartItem::findOrFail($itemId);
        $this->assertSame($cartId, $item->cart->getKey());
        $this->assertSame($productId, $item->product->getKey());

        $cart = Cart::findOrFail($cartId);
        $this->assertSame($profileId, $cart->customerProfile->getKey());
    }

    public function test_authenticated_customer_cannot_modify_another_customers_cart_item(): void
    {
        $ownerProfileId = $this->createCustomerProfile('owner@example.com');
        $otherProfileId = $this->createCustomerProfile('other@example.com');
        $ownerCartId = DB::table('carts')->insertGetId([
            'customer_profile_id' => $ownerProfileId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $otherCartId = DB::table('carts')->insertGetId([
            'customer_profile_id' => $otherProfileId,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
        $productId = $this->createProduct('CART-OWNER');
        $ownerItemId = DB::table('cart_items')->insertGetId([
            'cart_id' => $ownerCartId,
            'product_id' => $productId,
            'quantity' => 1,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $otherUser = User::findOrFail(
            DB::table('customer_profiles')->where('id', $otherProfileId)->value('user_id')
        );

        $this->actingAs($otherUser);

        $response = $this->patchJson('/api/cart/items/'.$ownerItemId, [
            'quantity' => 2,
        ]);

        $response->assertForbidden();
        $this->assertSame(1, (int) DB::table('cart_items')->where('id', $ownerItemId)->value('quantity'));

        $this->assertDatabaseHas('carts', ['id' => $ownerCartId]);
        $this->assertDatabaseHas('carts', ['id' => $otherCartId]);
    }

    public function test_cart_item_add_and_update_api_operations_preserve_ownership(): void
    {
        $profileId = $this->createCustomerProfile('cart-api@example.com');
        $userId = (int) DB::table('customer_profiles')->where('id', $profileId)->value('user_id');
        $user = User::findOrFail($userId);
        $productId = $this->createProduct('CART-API');

        $this->actingAs($user);

        $create = $this->postJson('/api/cart/items', [
            'product_id' => $productId,
            'quantity' => 2,
        ]);
        $create->assertStatus(201);

        $itemId = (int) DB::table('cart_items')
            ->join('carts', 'carts.id', '=', 'cart_items.cart_id')
            ->where('carts.customer_profile_id', $profileId)
            ->where('cart_items.product_id', $productId)
            ->value('cart_items.id');

        $update = $this->patchJson('/api/cart/items/'.$itemId, [
            'quantity' => 3,
        ]);
        $update->assertOk();

        $this->assertSame(3, (int) DB::table('cart_items')->where('id', $itemId)->value('quantity'));

        $delete = $this->deleteJson('/api/cart/items/'.$itemId);
        $delete->assertOk();
        $this->assertDatabaseMissing('cart_items', ['id' => $itemId]);
    }

    private function createCustomerProfile(string $email): int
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

        return (int) DB::table('customer_profiles')->insertGetId([
            'user_id' => $userId,
            'full_name' => 'Cart Customer',
            'mobile_number' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createProduct(string $sku): int
    {
        return (int) DB::table('products')->insertGetId([
            'sku' => $sku,
            'name' => 'Cart Product',
            'description' => null,
            'base_price' => '150.00',
            'is_active' => true,
            'is_available' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }
}
