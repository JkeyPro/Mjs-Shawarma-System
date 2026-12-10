<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->decimal('base_price', 12, 2);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_available')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE public.products
             ADD CONSTRAINT products_sku_not_blank_check CHECK (btrim(sku) <> ''),
             ADD CONSTRAINT products_name_not_blank_check CHECK (btrim(name) <> ''),
             ADD CONSTRAINT products_base_price_positive_check CHECK (base_price > 0)"
        );

        Schema::create('ingredients', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name', 150);
            $table->string('unit', 32);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE public.ingredients
             ADD CONSTRAINT ingredients_code_not_blank_check CHECK (btrim(code) <> ''),
             ADD CONSTRAINT ingredients_name_not_blank_check CHECK (btrim(name) <> ''),
             ADD CONSTRAINT ingredients_unit_not_blank_check CHECK (btrim(unit) <> '')"
        );

        Schema::create('product_ingredients', function (Blueprint $table): void {
            $table->foreignId('product_id');
            $table->foreignId('ingredient_id');
            $table->decimal('quantity_per_unit', 12, 6);
            $table->primary(['product_id', 'ingredient_id']);
            $table->foreign('product_id')
                ->references('id')
                ->on('products')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('ingredient_id')
                ->references('id')
                ->on('ingredients')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'ALTER TABLE public.product_ingredients
             ADD CONSTRAINT product_ingredients_quantity_positive_check
             CHECK (quantity_per_unit > 0)'
        );

        Schema::create('inventory_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->nullable();
            $table->foreignId('mobile_cart_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('location_id')
                ->references('id')
                ->on('locations')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('mobile_cart_id')
                ->references('id')
                ->on('mobile_carts')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'ALTER TABLE public.inventory_accounts
             ADD CONSTRAINT inventory_accounts_exact_owner_check
             CHECK (
                 (location_id IS NOT NULL AND mobile_cart_id IS NULL)
                 OR
                 (location_id IS NULL AND mobile_cart_id IS NOT NULL)
             )'
        );

        DB::statement(
            'CREATE UNIQUE INDEX inventory_accounts_branch_unique
             ON public.inventory_accounts (location_id)
             WHERE location_id IS NOT NULL'
        );

        DB::statement(
            'CREATE UNIQUE INDEX inventory_accounts_mobile_cart_unique
             ON public.inventory_accounts (mobile_cart_id)
             WHERE mobile_cart_id IS NOT NULL'
        );

        Schema::create('inventory_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_account_id');
            $table->foreignId('ingredient_id');
            $table->decimal('on_hand_quantity', 12, 6)->default(0);
            $table->decimal('reserved_quantity', 12, 6)->default(0);
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(
                ['inventory_account_id', 'ingredient_id'],
                'inventory_balances_account_ingredient_unique'
            );
            $table->foreign('inventory_account_id')
                ->references('id')
                ->on('inventory_accounts')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('ingredient_id')
                ->references('id')
                ->on('ingredients')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'ALTER TABLE public.inventory_balances
             ADD CONSTRAINT inventory_balances_quantities_check
             CHECK (
                 on_hand_quantity >= 0
                 AND reserved_quantity >= 0
                 AND reserved_quantity <= on_hand_quantity
             )'
        );

        DB::statement(
            'CREATE INDEX inventory_balances_account_index
             ON public.inventory_balances (inventory_account_id)'
        );

        DB::statement(
            'CREATE INDEX inventory_balances_ingredient_index
             ON public.inventory_balances (ingredient_id)'
        );

        Schema::create('inventory_reservations', function (Blueprint $table): void {
            $table->id();
            $table->string('order_reference', 64)->nullable();
            $table->foreignId('location_id');
            $table->foreignId('mobile_cart_id')->nullable();
            $table->foreignId('ingredient_id');
            $table->decimal('reserved_quantity', 12, 6);
            $table->text('status');
            $table->timestampTz('reserved_at')->useCurrent();
            $table->timestampTz('committed_at')->nullable();
            $table->timestampTz('released_at')->nullable();
            $table->text('release_reason')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('location_id')
                ->references('id')
                ->on('locations')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('mobile_cart_id')
                ->references('id')
                ->on('mobile_carts')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('ingredient_id')
                ->references('id')
                ->on('ingredients')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.inventory_reservations
             ADD CONSTRAINT inventory_reservations_quantity_positive_check
             CHECK (reserved_quantity > 0),
             ADD CONSTRAINT inventory_reservations_status_check
             CHECK (status IN ('active', 'committed', 'released')),
             ADD CONSTRAINT inventory_reservations_lifecycle_check
             CHECK (
                 (status = 'active'
                  AND committed_at IS NULL
                  AND released_at IS NULL)
                 OR
                 (status = 'committed'
                  AND committed_at IS NOT NULL
                  AND released_at IS NULL)
                 OR
                 (status = 'released'
                  AND released_at IS NOT NULL
                  AND committed_at IS NULL)
             )"
        );

        DB::statement(
            'CREATE INDEX inventory_reservations_order_reference_index
             ON public.inventory_reservations (order_reference)'
        );

        DB::statement(
            'CREATE INDEX inventory_reservations_location_status_index
             ON public.inventory_reservations (location_id, status)'
        );

        Schema::create('inventory_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_account_id');
            $table->foreignId('ingredient_id');
            $table->string('order_reference', 64)->nullable();
            $table->string('transaction_type', 32);
            $table->decimal('quantity_change', 12, 6);
            $table->decimal('on_hand_before', 12, 6);
            $table->decimal('on_hand_after', 12, 6);
            $table->decimal('reserved_before', 12, 6);
            $table->decimal('reserved_after', 12, 6);
            $table->string('actor_type', 32)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestampTz('occurred_at')->useCurrent();
            $table->text('reason')->nullable();
            $table->foreign('inventory_account_id')
                ->references('id')
                ->on('inventory_accounts')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('ingredient_id')
                ->references('id')
                ->on('ingredients')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'ALTER TABLE public.inventory_transactions
             ADD CONSTRAINT inventory_transactions_quantity_change_nonzero_check
             CHECK (quantity_change <> 0),
             ADD CONSTRAINT inventory_transactions_before_after_check
             CHECK (
                 on_hand_before >= 0
                 AND on_hand_after >= 0
                 AND reserved_before >= 0
                 AND reserved_after >= 0
                 AND reserved_before <= on_hand_before
                 AND reserved_after <= on_hand_after
             ),
             ADD CONSTRAINT inventory_transactions_actor_check
             CHECK (
                 (actor_type IS NULL AND actor_id IS NULL)
                 OR
                 (actor_type IS NOT NULL AND actor_id IS NOT NULL)
             )'
        );

        DB::statement(
            'CREATE INDEX inventory_transactions_account_ingredient_index
             ON public.inventory_transactions (inventory_account_id, ingredient_id, occurred_at)'
        );

        DB::unprepared(
            'CREATE OR REPLACE FUNCTION public.inventory_transactions_preserve_history()
             RETURNS trigger
             LANGUAGE plpgsql
             AS $function$
             BEGIN
                 RAISE EXCEPTION \'inventory transaction history is immutable\';
             END;
             $function$'
        );

        DB::statement(
            'CREATE TRIGGER inventory_transactions_immutable_before_update
             BEFORE UPDATE ON public.inventory_transactions
             FOR EACH ROW
             EXECUTE FUNCTION public.inventory_transactions_preserve_history()'
        );

        DB::statement(
            'CREATE TRIGGER inventory_transactions_immutable_before_delete
             BEFORE DELETE ON public.inventory_transactions
             FOR EACH ROW
             EXECUTE FUNCTION public.inventory_transactions_preserve_history()'
        );

        foreach ([
            'products',
            'ingredients',
            'product_ingredients',
            'inventory_accounts',
            'inventory_balances',
            'inventory_reservations',
        ] as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.{$table} TO shawarma_app"
            );
        }

        DB::statement(
            'GRANT SELECT, INSERT ON TABLE public.inventory_transactions TO shawarma_app'
        );

        foreach ([
            'products',
            'ingredients',
            'inventory_accounts',
            'inventory_balances',
            'inventory_reservations',
            'inventory_transactions',
        ] as $table) {
            DB::statement(
                "GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO shawarma_app"
            );
        }
    }

    public function down(): void
    {
        DB::statement(
            'DROP TRIGGER IF EXISTS inventory_transactions_immutable_before_delete ON public.inventory_transactions'
        );
        DB::statement(
            'DROP TRIGGER IF EXISTS inventory_transactions_immutable_before_update ON public.inventory_transactions'
        );
        DB::statement(
            'DROP FUNCTION IF EXISTS public.inventory_transactions_preserve_history()'
        );

        Schema::dropIfExists('inventory_transactions');
        Schema::dropIfExists('inventory_reservations');
        Schema::dropIfExists('inventory_balances');
        Schema::dropIfExists('inventory_accounts');
        Schema::dropIfExists('product_ingredients');
        Schema::dropIfExists('ingredients');
        Schema::dropIfExists('products');
    }
};
