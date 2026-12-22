<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 128)->unique();
            $table->text('value')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE public.app_settings
             ADD CONSTRAINT app_settings_key_not_blank_check
             CHECK (btrim(key) <> '')"
        );

        DB::table('app_settings')->insert([
            [
                'key' => 'minimum_order_enabled',
                'value' => 'false',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'minimum_order_amount',
                'value' => '0.00',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        Schema::table('locations', function (Blueprint $table): void {
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->timestampTz('routing_coordinates_confirmed_at')->nullable();
        });

        Schema::table('mobile_carts', function (Blueprint $table): void {
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->timestampTz('routing_coordinates_confirmed_at')->nullable();
        });

        DB::statement(
            'ALTER TABLE public.customer_addresses
             ADD CONSTRAINT customer_addresses_confirmed_pin_check
             CHECK (
                 (latitude IS NULL AND longitude IS NULL AND map_pin_confirmed_at IS NULL)
                 OR
                 (latitude IS NOT NULL AND longitude IS NOT NULL AND map_pin_confirmed_at IS NOT NULL)
             )'
        );

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('order_number', 32)->unique();
            $table->foreignId('customer_profile_id');
            $table->foreignId('assigned_location_id');
            $table->foreignId('assigned_mobile_cart_id')->nullable();
            $table->foreignId('customer_address_id');
            $table->text('status');
            $table->text('payment_status');
            $table->decimal('subtotal_snapshot', 12, 2);
            $table->decimal('product_discount_snapshot', 12, 2)->default(0);
            $table->decimal('delivery_fee_snapshot', 12, 2)->default(0);
            $table->decimal('free_delivery_discount_snapshot', 12, 2)->default(0);
            $table->decimal('final_total_snapshot', 12, 2);
            $table->timestampTz('gcash_deadline_at')->nullable();
            $table->timestampTz('submitted_at')->useCurrent();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampTz('expired_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('customer_profile_id')->references('id')->on('customer_profiles')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('assigned_location_id')->references('id')->on('locations')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('assigned_mobile_cart_id')->references('id')->on('mobile_carts')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('customer_address_id')->references('id')->on('customer_addresses')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.orders
             ADD CONSTRAINT orders_status_check
             CHECK (status IN (
                 'pending_payment','confirmed','preparing','ready','out_for_delivery',
                 'completed','delivery_failed','cancelled','expired'
             )),
             ADD CONSTRAINT orders_payment_status_check
             CHECK (payment_status IN (
                 'unpaid','pending_verification','paid','rejected','cancelled','refunded','partially_refunded'
             )),
             ADD CONSTRAINT orders_financial_snapshots_check
             CHECK (
                 subtotal_snapshot >= 0
                 AND product_discount_snapshot >= 0
                 AND delivery_fee_snapshot >= 0
                 AND free_delivery_discount_snapshot >= 0
                 AND final_total_snapshot >= 0
             )"
        );

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->foreignId('product_id');
            $table->string('product_name_snapshot', 150);
            $table->decimal('unit_price_snapshot', 12, 2);
            $table->integer('quantity');
            $table->decimal('line_total_snapshot', 12, 2);
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement(
            'ALTER TABLE public.order_items
             ADD CONSTRAINT order_items_quantity_positive_check CHECK (quantity > 0),
             ADD CONSTRAINT order_items_price_snapshot_check
             CHECK (unit_price_snapshot >= 0 AND line_total_snapshot >= 0)'
        );

        Schema::create('order_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->text('from_status')->nullable();
            $table->text('to_status');
            $table->foreignId('actor_user_id')->nullable();
            $table->foreignId('actor_employee_id')->nullable();
            $table->text('reason')->nullable();
            $table->timestampTz('occurred_at')->useCurrent();
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('actor_user_id')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('actor_employee_id')->references('id')->on('employees')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('order_assignment_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->foreignId('previous_location_id')->nullable();
            $table->foreignId('previous_mobile_cart_id')->nullable();
            $table->foreignId('new_location_id');
            $table->foreignId('new_mobile_cart_id')->nullable();
            $table->foreignId('inventory_account_id');
            $table->foreignId('manager_employee_id')->nullable();
            $table->text('assignment_method');
            $table->string('provider', 64)->nullable();
            $table->string('routing_profile', 32)->nullable();
            $table->decimal('returned_road_distance_meters', 12, 3)->nullable();
            $table->text('reason')->nullable();
            $table->timestampTz('occurred_at')->useCurrent();
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('new_location_id')->references('id')->on('locations')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('manager_employee_id')->references('id')->on('employees')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.order_assignment_history
             ADD CONSTRAINT order_assignment_history_method_check
             CHECK (assignment_method IN ('automatic','manager_override','customer_choice'))"
        );

        Schema::table('inventory_reservations', function (Blueprint $table): void {
            $table->foreignId('order_id')->nullable();
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement(
            'CREATE INDEX orders_customer_submitted_index
             ON public.orders (customer_profile_id, submitted_at DESC)'
        );
        DB::statement(
            'CREATE INDEX orders_location_status_index
             ON public.orders (assigned_location_id, status)'
        );

        foreach ([
            'orders',
            'order_items',
            'order_status_history',
            'order_assignment_history',
            'app_settings',
        ] as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.{$table} TO shawarma_app"
            );
        }

        foreach ([
            'orders',
            'order_items',
            'order_status_history',
            'order_assignment_history',
            'app_settings',
        ] as $table) {
            DB::statement(
                "GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO shawarma_app"
            );
        }

        DB::statement(
            'GRANT USAGE, SELECT ON SEQUENCE public.inventory_reservations_id_seq TO shawarma_app'
        );
    }

    public function down(): void
    {
        Schema::table('inventory_reservations', function (Blueprint $table): void {
            $table->dropForeign(['order_id']);
            $table->dropColumn('order_id');
        });
        Schema::dropIfExists('order_assignment_history');
        Schema::dropIfExists('order_status_history');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::table('mobile_carts', function (Blueprint $table): void {
            $table->dropColumn([
                'latitude',
                'longitude',
                'routing_coordinates_confirmed_at',
            ]);
        });
        Schema::table('locations', function (Blueprint $table): void {
            $table->dropColumn([
                'latitude',
                'longitude',
                'routing_coordinates_confirmed_at',
            ]);
        });
        DB::statement(
            'ALTER TABLE public.customer_addresses
             DROP CONSTRAINT IF EXISTS customer_addresses_confirmed_pin_check'
        );
        Schema::dropIfExists('app_settings');
    }
};
