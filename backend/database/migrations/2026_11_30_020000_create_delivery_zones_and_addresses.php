<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('barangays', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('code', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE public.barangays
             ADD CONSTRAINT barangays_name_not_blank_check
             CHECK (btrim(name) <> '')"
        );

        DB::statement(
            'CREATE UNIQUE INDEX barangays_normalized_name_unique
             ON public.barangays (lower(btrim(name)))'
        );

        DB::statement(
            'CREATE UNIQUE INDEX barangays_code_unique
             ON public.barangays (code)
             WHERE code IS NOT NULL'
        );

        Schema::create('delivery_zones', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->decimal('fixed_delivery_fee', 12, 2);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_employee_id');
            $table->foreignId('updated_by_employee_id');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('created_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('updated_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.delivery_zones
             ADD CONSTRAINT delivery_zones_name_not_blank_check
             CHECK (btrim(name) <> ''),
             ADD CONSTRAINT delivery_zones_fee_nonnegative_check
             CHECK (fixed_delivery_fee >= 0)"
        );

        DB::statement(
            'CREATE UNIQUE INDEX delivery_zones_normalized_name_unique
             ON public.delivery_zones (lower(btrim(name)))'
        );

        Schema::create('delivery_zone_barangays', function (Blueprint $table): void {
            $table->foreignId('delivery_zone_id');
            $table->foreignId('barangay_id');
            $table->foreignId('assigned_by_employee_id');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['delivery_zone_id', 'barangay_id']);

            $table->foreign('delivery_zone_id')
                ->references('id')
                ->on('delivery_zones')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('barangay_id')
                ->references('id')
                ->on('barangays')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('assigned_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'CREATE INDEX delivery_zone_barangays_barangay_index
             ON public.delivery_zone_barangays (barangay_id)'
        );

        Schema::create('customer_addresses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_profile_id');
            $table->string('label', 64)->nullable();
            $table->string('recipient_full_name', 150);
            $table->string('recipient_mobile_number', 32);
            $table->text('full_address');
            $table->foreignId('barangay_id');
            $table->text('landmark')->nullable();
            $table->text('delivery_instructions')->nullable();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->timestampTz('map_pin_confirmed_at')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('customer_profile_id')
                ->references('id')
                ->on('customer_profiles')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('barangay_id')
                ->references('id')
                ->on('barangays')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.customer_addresses
             ADD CONSTRAINT customer_addresses_recipient_name_not_blank_check
             CHECK (btrim(recipient_full_name) <> ''),
             ADD CONSTRAINT customer_addresses_mobile_not_blank_check
             CHECK (btrim(recipient_mobile_number) <> ''),
             ADD CONSTRAINT customer_addresses_full_address_not_blank_check
             CHECK (btrim(full_address) <> '')"
        );

        DB::statement(
            'CREATE UNIQUE INDEX customer_addresses_one_default_per_customer
             ON public.customer_addresses (customer_profile_id)
             WHERE is_default = true'
        );

        DB::statement(
            'CREATE INDEX customer_addresses_customer_index
             ON public.customer_addresses (customer_profile_id)'
        );

        DB::statement(
            'CREATE INDEX customer_addresses_barangay_index
             ON public.customer_addresses (barangay_id)'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.delivery_zones_require_manager()
             RETURNS trigger
             LANGUAGE plpgsql
             AS $function$
             DECLARE
                 acting_employee_id BIGINT;
             BEGIN
                 IF TG_OP = 'INSERT' THEN
                     acting_employee_id := NEW.created_by_employee_id;
                 ELSE
                     acting_employee_id := NEW.updated_by_employee_id;
                 END IF;

                 IF NOT EXISTS (
                     SELECT 1
                     FROM public.employees e
                     JOIN public.employee_roles er ON er.employee_id = e.id
                     JOIN public.roles r ON r.id = er.role_id
                     WHERE e.id = acting_employee_id
                       AND r.name = 'manager'
                 ) THEN
                     RAISE EXCEPTION
                         'delivery zone changes require an authorized Manager'
                         USING ERRCODE = '23514',
                               CONSTRAINT = 'delivery_zones_manager_required';
                 END IF;

                 RETURN NEW;
             END;
             $function$
            SQL);

        DB::statement(
            'CREATE TRIGGER delivery_zones_manager_before_write
             BEFORE INSERT OR UPDATE ON public.delivery_zones
             FOR EACH ROW
             EXECUTE FUNCTION public.delivery_zones_require_manager()'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.delivery_zone_barangays_require_manager()
             RETURNS trigger
             LANGUAGE plpgsql
             AS $function$
             BEGIN
                 IF NOT EXISTS (
                     SELECT 1
                     FROM public.employees e
                     JOIN public.employee_roles er ON er.employee_id = e.id
                     JOIN public.roles r ON r.id = er.role_id
                     WHERE e.id = NEW.assigned_by_employee_id
                       AND r.name = 'manager'
                 ) THEN
                     RAISE EXCEPTION
                         'delivery zone barangay assignments require an authorized Manager'
                         USING ERRCODE = '23514',
                               CONSTRAINT = 'delivery_zone_barangays_manager_required';
                 END IF;

                 RETURN NEW;
             END;
             $function$
            SQL);

        DB::statement(
            'CREATE TRIGGER delivery_zone_barangays_manager_before_write
             BEFORE INSERT OR UPDATE ON public.delivery_zone_barangays
             FOR EACH ROW
             EXECUTE FUNCTION public.delivery_zone_barangays_require_manager()'
        );

        foreach ([
            'barangays',
            'delivery_zones',
            'delivery_zone_barangays',
            'customer_addresses',
        ] as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.{$table} TO shawarma_app"
            );
        }

        foreach ([
            'barangays',
            'delivery_zones',
            'customer_addresses',
        ] as $table) {
            DB::statement(
                "GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO shawarma_app"
            );
        }
    }

    public function down(): void
    {
        DB::statement(
            'DROP TRIGGER IF EXISTS delivery_zone_barangays_manager_before_write ON public.delivery_zone_barangays'
        );
        DB::statement(
            'DROP TRIGGER IF EXISTS delivery_zones_manager_before_write ON public.delivery_zones'
        );
        DB::statement(
            'DROP FUNCTION IF EXISTS public.delivery_zone_barangays_require_manager()'
        );
        DB::statement(
            'DROP FUNCTION IF EXISTS public.delivery_zones_require_manager()'
        );

        Schema::dropIfExists('customer_addresses');
        Schema::dropIfExists('delivery_zone_barangays');
        Schema::dropIfExists('delivery_zones');
        Schema::dropIfExists('barangays');
    }
};
