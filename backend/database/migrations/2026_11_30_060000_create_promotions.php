<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name', 150);
            $table->text('type');
            $table->text('discount_type');
            $table->decimal('discount_value', 12, 2)->default(0);
            $table->decimal('maximum_discount', 12, 2)->nullable();
            $table->decimal('minimum_eligible_subtotal', 12, 2)->default(0);
            $table->integer('total_usage_limit')->nullable();
            $table->integer('per_customer_usage_limit')->nullable();
            $table->text('customer_scope')->default('all');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('online_only')->default(true);
            $table->foreignId('created_by_employee_id');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('created_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.promotions
             ADD CONSTRAINT promotions_code_normalized_check
                 CHECK (code = upper(btrim(code)) AND btrim(code) <> ''),
             ADD CONSTRAINT promotions_name_not_blank_check
                 CHECK (btrim(name) <> ''),
             ADD CONSTRAINT promotions_type_check
                 CHECK (type IN ('product', 'free_delivery')),
             ADD CONSTRAINT promotions_discount_check
                 CHECK (
                     (type = 'product'
                      AND discount_type IN ('percentage', 'fixed_amount')
                      AND discount_value > 0
                      AND (
                          (discount_type = 'percentage'
                           AND discount_value <= 100
                           AND maximum_discount IS NOT NULL
                           AND maximum_discount > 0)
                          OR
                          (discount_type = 'fixed_amount'
                           AND maximum_discount IS NULL)
                      ))
                     OR
                     (type = 'free_delivery'
                      AND discount_type = 'free_delivery'
                      AND discount_value = 0
                      AND maximum_discount IS NULL)
                 ),
             ADD CONSTRAINT promotions_subtotal_nonnegative_check
                 CHECK (minimum_eligible_subtotal >= 0),
             ADD CONSTRAINT promotions_usage_limits_positive_check
                 CHECK (
                     (total_usage_limit IS NULL OR total_usage_limit > 0)
                     AND (per_customer_usage_limit IS NULL OR per_customer_usage_limit > 0)
                 ),
             ADD CONSTRAINT promotions_customer_scope_check
                 CHECK (customer_scope IN ('all', 'selected')),
             ADD CONSTRAINT promotions_date_range_check
                 CHECK (ends_at IS NULL OR ends_at > starts_at),
             ADD CONSTRAINT promotions_online_only_check
                 CHECK (online_only)"
        );

        Schema::create('promotion_products', function (Blueprint $table): void {
            $table->foreignId('promotion_id');
            $table->foreignId('product_id');
            $table->primary(['promotion_id', 'product_id']);
            $table->foreign('promotion_id')
                ->references('id')
                ->on('promotions')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('product_id')
                ->references('id')
                ->on('products')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        Schema::create('promotion_customers', function (Blueprint $table): void {
            $table->foreignId('promotion_id');
            $table->foreignId('customer_profile_id');
            $table->primary(['promotion_id', 'customer_profile_id']);
            $table->foreign('promotion_id')
                ->references('id')
                ->on('promotions')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('customer_profile_id')
                ->references('id')
                ->on('customer_profiles')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        Schema::create('order_promotions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->foreignId('promotion_id');
            $table->string('code_snapshot', 64);
            $table->string('name_snapshot', 150);
            $table->text('type_snapshot');
            $table->text('discount_type_snapshot');
            $table->decimal('discount_value_snapshot', 12, 2);
            $table->decimal('eligible_subtotal_snapshot', 12, 2);
            $table->decimal('discount_amount_snapshot', 12, 2);
            $table->jsonb('eligible_product_ids_snapshot')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['order_id', 'promotion_id']);
            $table->foreign('order_id')
                ->references('id')
                ->on('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('promotion_id')
                ->references('id')
                ->on('promotions')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.order_promotions
             ADD CONSTRAINT order_promotions_snapshot_check
                 CHECK (
                     type_snapshot IN ('product', 'free_delivery')
                     AND discount_amount_snapshot > 0
                     AND eligible_subtotal_snapshot >= 0
                 )"
        );

        Schema::create('promotion_usages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promotion_id');
            $table->foreignId('order_id');
            $table->foreignId('customer_profile_id');
            $table->timestampTz('used_at')->useCurrent();
            $table->unique(['promotion_id', 'order_id']);
            $table->foreign('promotion_id')
                ->references('id')
                ->on('promotions')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('order_id')
                ->references('id')
                ->on('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('customer_profile_id')
                ->references('id')
                ->on('customer_profiles')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'CREATE INDEX promotion_usages_customer_index
             ON public.promotion_usages (promotion_id, customer_profile_id)'
        );

        DB::statement(
            "CREATE OR REPLACE FUNCTION public.promotion_history_is_immutable()
             RETURNS trigger
             LANGUAGE plpgsql
             AS \$function\$
             BEGIN
                 RAISE EXCEPTION 'promotion redemption history is immutable'
                     USING ERRCODE = '23514';
             END;
             \$function\$"
        );

        foreach (['order_promotions', 'promotion_usages'] as $table) {
            DB::statement(
                "CREATE TRIGGER {$table}_immutable_before_update
                 BEFORE UPDATE ON public.{$table}
                 FOR EACH ROW EXECUTE FUNCTION public.promotion_history_is_immutable()"
            );
            DB::statement(
                "CREATE TRIGGER {$table}_immutable_before_delete
                 BEFORE DELETE ON public.{$table}
                 FOR EACH ROW EXECUTE FUNCTION public.promotion_history_is_immutable()"
            );
        }

        foreach ([
            'promotions',
            'promotion_products',
            'promotion_customers',
            'order_promotions',
            'promotion_usages',
        ] as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.{$table} TO shawarma_app"
            );
        }

        foreach (['promotions', 'order_promotions', 'promotion_usages'] as $table) {
            DB::statement(
                "GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO shawarma_app"
            );
        }
    }

    public function down(): void
    {
        foreach (['order_promotions', 'promotion_usages'] as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_before_delete ON public.{$table}");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_before_update ON public.{$table}");
        }

        Schema::dropIfExists('promotion_usages');
        Schema::dropIfExists('order_promotions');
        Schema::dropIfExists('promotion_customers');
        Schema::dropIfExists('promotion_products');
        Schema::dropIfExists('promotions');
        DB::statement('DROP FUNCTION IF EXISTS public.promotion_history_is_immutable()');
    }
};
