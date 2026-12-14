<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_profile_id')->unique();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('customer_profile_id')
                ->references('id')
                ->on('customer_profiles')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        Schema::create('cart_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cart_id');
            $table->foreignId('product_id');
            $table->integer('quantity');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['cart_id', 'product_id'], 'cart_items_cart_product_unique');

            $table->foreign('cart_id')
                ->references('id')
                ->on('carts')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
            $table->foreign('product_id')
                ->references('id')
                ->on('products')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'ALTER TABLE public.cart_items
             ADD CONSTRAINT cart_items_quantity_positive_check
             CHECK (quantity > 0)'
        );

        DB::statement(
            'CREATE INDEX cart_items_cart_index ON public.cart_items (cart_id)'
        );
        DB::statement(
            'CREATE INDEX cart_items_product_index ON public.cart_items (product_id)'
        );

        foreach (['carts', 'cart_items'] as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.{$table} TO shawarma_app"
            );
        }

        foreach (['carts', 'cart_items'] as $table) {
            DB::statement(
                "GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO shawarma_app"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }
};
