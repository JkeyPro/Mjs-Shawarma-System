<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\InventoryAccount;
use App\Models\InventoryReservation;
use App\Models\InventoryTransaction;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ProductInventoryFoundationMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const TIMESTAMP = '2026-11-30 05:00:00+00:00';

    public function test_product_inventory_tables_use_bigint_numeric_and_timestamptz_types(): void
    {
        $columns = DB::select(
            <<<'SQL'
            SELECT table_name, column_name, data_type, numeric_precision, numeric_scale
            FROM information_schema.columns
            WHERE table_schema = 'public'
              AND table_name IN (
                  'products',
                  'ingredients',
                  'inventory_accounts',
                  'inventory_balances',
                  'inventory_reservations',
                  'inventory_transactions'
              )
              AND column_name IN (
                  'id',
                  'base_price',
                  'quantity_per_unit',
                  'on_hand_quantity',
                  'reserved_quantity',
                  'quantity_change',
                  'created_at',
                  'updated_at',
                  'reserved_at',
                  'occurred_at'
              )
            SQL
        );

        $types = collect($columns)->mapWithKeys(
            fn (object $column): array => [
                $column->table_name.'.'.$column->column_name => [
                    'type' => $column->data_type,
                    'precision' => $column->numeric_precision,
                    'scale' => $column->numeric_scale,
                ],
            ]
        );

        foreach ([
            'products.id',
            'ingredients.id',
            'inventory_accounts.id',
            'inventory_balances.id',
            'inventory_reservations.id',
            'inventory_transactions.id',
        ] as $column) {
            $this->assertSame('bigint', $types->get($column)['type']);
        }

        $this->assertSame('numeric', $types->get('products.base_price')['type']);
        $this->assertSame(12, $types->get('products.base_price')['precision']);
        $this->assertSame(2, $types->get('products.base_price')['scale']);

        foreach ([
            'inventory_balances.on_hand_quantity',
            'inventory_balances.reserved_quantity',
            'inventory_reservations.reserved_quantity',
            'inventory_transactions.quantity_change',
        ] as $column) {
            $this->assertSame(12, $types->get($column)['precision']);
            $this->assertSame(6, $types->get($column)['scale']);
        }

        foreach ([
            'products.created_at',
            'ingredients.created_at',
            'inventory_accounts.created_at',
            'inventory_reservations.reserved_at',
            'inventory_transactions.occurred_at',
        ] as $column) {
            $this->assertSame('timestamp with time zone', $types->get($column)['type']);
        }
    }

    public function test_products_recipes_and_ingredients_have_relationships(): void
    {
        $productId = DB::table('products')->insertGetId([
            'sku' => 'SHA-001',
            'name' => 'Shawarma',
            'description' => 'Test product',
            'base_price' => '199.99',
            'is_active' => true,
            'is_available' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $ingredientId = DB::table('ingredients')->insertGetId([
            'code' => 'CHICKEN',
            'name' => 'Chicken',
            'unit' => 'gram',
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        DB::table('product_ingredients')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingredientId,
            'quantity_per_unit' => '125.500000',
        ]);

        $product = Product::findOrFail($productId);
        $ingredient = Ingredient::findOrFail($ingredientId);

        $this->assertTrue($product->ingredients()->whereKey($ingredientId)->exists());
        $this->assertTrue($ingredient->products()->whereKey($productId)->exists());
    }

    public function test_duplicate_recipe_entry_is_rejected(): void
    {
        $productId = $this->createProduct('SHA-002');
        $ingredientId = $this->createIngredient('BEEF');

        DB::table('product_ingredients')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingredientId,
            'quantity_per_unit' => '100.000000',
        ]);

        $this->expectException(QueryException::class);
        DB::table('product_ingredients')->insert([
            'product_id' => $productId,
            'ingredient_id' => $ingredientId,
            'quantity_per_unit' => '150.000000',
        ]);
    }

    public function test_non_positive_product_recipe_and_price_values_are_rejected(): void
    {
        $this->expectException(QueryException::class);
        DB::table('products')->insert([
            'sku' => 'SHA-ZERO',
            'name' => 'Invalid',
            'description' => null,
            'base_price' => '0.00',
            'is_active' => true,
            'is_available' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_inventory_accounts_require_exactly_one_owner(): void
    {
        $locationId = $this->createLocation('BRANCH-INV-001');
        $cartId = $this->createMobileCart('CART-INV-001');

        $branchAccountId = DB::table('inventory_accounts')->insertGetId([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $cartAccountId = DB::table('inventory_accounts')->insertGetId([
            'location_id' => null,
            'mobile_cart_id' => $cartId,
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->assertInstanceOf(InventoryAccount::class, InventoryAccount::findOrFail($branchAccountId));
        $this->assertInstanceOf(InventoryAccount::class, InventoryAccount::findOrFail($cartAccountId));
        $this->assertSame($locationId, InventoryAccount::findOrFail($branchAccountId)->location->getKey());
        $this->assertSame($cartId, InventoryAccount::findOrFail($cartAccountId)->mobileCart->getKey());
    }

    public function test_inventory_accounts_reject_two_owners_and_duplicate_branch_owner(): void
    {
        $locationId = $this->createLocation('BRANCH-INV-002');
        $cartId = $this->createMobileCart('CART-INV-002');

        DB::table('inventory_accounts')->insert([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->expectException(QueryException::class);
        DB::table('inventory_accounts')->insert([
            'location_id' => $locationId,
            'mobile_cart_id' => $cartId,
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_duplicate_branch_inventory_owner_is_rejected(): void
    {
        $locationId = $this->createLocation('BRANCH-INV-003');

        DB::table('inventory_accounts')->insert([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->expectException(QueryException::class);
        DB::table('inventory_accounts')->insert([
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'is_active' => true,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_inventory_balance_rejects_negative_or_over_reserved_quantities(): void
    {
        $locationId = $this->createLocation('BRANCH-INV-004');
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('RICE');

        $this->expectException(QueryException::class);
        DB::table('inventory_balances')->insert([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '10.000000',
            'reserved_quantity' => '11.000000',
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_inventory_balance_duplicate_is_rejected(): void
    {
        $locationId = $this->createLocation('BRANCH-INV-005');
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('PITA');

        DB::table('inventory_balances')->insert([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '50.000000',
            'reserved_quantity' => '5.000000',
            'updated_at' => self::TIMESTAMP,
        ]);

        $this->expectException(QueryException::class);
        DB::table('inventory_balances')->insert([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'on_hand_quantity' => '60.000000',
            'reserved_quantity' => '0.000000',
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_reservation_lifecycle_and_quantity_validation(): void
    {
        $locationId = $this->createLocation('BRANCH-INV-006');
        $ingredientId = $this->createIngredient('SAUCE');

        $reservationId = DB::table('inventory_reservations')->insertGetId([
            'order_reference' => 'ORDER-001',
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'ingredient_id' => $ingredientId,
            'reserved_quantity' => '2.500000',
            'status' => 'active',
            'reserved_at' => self::TIMESTAMP,
            'committed_at' => null,
            'released_at' => null,
            'release_reason' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);

        $reservation = InventoryReservation::findOrFail($reservationId);
        $this->assertSame('active', $reservation->status);
        $this->assertSame($locationId, $reservation->location->getKey());

        $this->expectException(QueryException::class);
        DB::table('inventory_reservations')->insert([
            'order_reference' => 'ORDER-002',
            'location_id' => $locationId,
            'mobile_cart_id' => null,
            'ingredient_id' => $ingredientId,
            'reserved_quantity' => '0.000000',
            'status' => 'active',
            'reserved_at' => self::TIMESTAMP,
            'committed_at' => null,
            'released_at' => null,
            'release_reason' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    public function test_inventory_transaction_history_is_immutable(): void
    {
        $locationId = $this->createLocation('BRANCH-INV-007');
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('VEGGIES');

        $transactionId = DB::table('inventory_transactions')->insertGetId([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'order_reference' => null,
            'transaction_type' => 'adjustment',
            'quantity_change' => '10.000000',
            'on_hand_before' => '0.000000',
            'on_hand_after' => '10.000000',
            'reserved_before' => '0.000000',
            'reserved_after' => '0.000000',
            'actor_type' => 'employee',
            'actor_id' => 1,
            'occurred_at' => self::TIMESTAMP,
            'reason' => 'Initial count',
        ]);

        $transaction = InventoryTransaction::findOrFail($transactionId);
        $this->assertSame($accountId, $transaction->inventoryAccount->getKey());

        $this->expectException(QueryException::class);
        DB::table('inventory_transactions')
            ->where('id', $transactionId)
            ->update(['reason' => 'Changed']);
    }

    public function test_inventory_transaction_history_cannot_be_deleted(): void
    {
        $locationId = $this->createLocation('BRANCH-INV-008');
        $accountId = $this->createBranchInventoryAccount($locationId);
        $ingredientId = $this->createIngredient('FRIES');

        $transactionId = DB::table('inventory_transactions')->insertGetId([
            'inventory_account_id' => $accountId,
            'ingredient_id' => $ingredientId,
            'order_reference' => null,
            'transaction_type' => 'adjustment',
            'quantity_change' => '5.000000',
            'on_hand_before' => '0.000000',
            'on_hand_after' => '5.000000',
            'reserved_before' => '0.000000',
            'reserved_after' => '0.000000',
            'actor_type' => null,
            'actor_id' => null,
            'occurred_at' => self::TIMESTAMP,
            'reason' => 'Initial count',
        ]);

        $this->expectException(QueryException::class);
        DB::table('inventory_transactions')->where('id', $transactionId)->delete();
    }

    private function createProduct(string $sku): int
    {
        return (int) DB::table('products')->insertGetId([
            'sku' => $sku,
            'name' => 'Test Product',
            'description' => null,
            'base_price' => '150.00',
            'is_active' => true,
            'is_available' => true,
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

    private function createLocation(string $code): int
    {
        return (int) DB::table('locations')->insertGetId([
            'location_code' => $code,
            'name' => $code,
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => self::TIMESTAMP,
            'updated_at' => self::TIMESTAMP,
        ]);
    }

    private function createMobileCart(string $code): int
    {
        return (int) DB::table('mobile_carts')->insertGetId([
            'asset_code' => $code,
            'status' => 'in_service',
            'status_changed_at' => self::TIMESTAMP,
            'retired_at' => null,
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
}
