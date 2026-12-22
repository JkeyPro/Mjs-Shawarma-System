<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_carts', function (Blueprint $table): void {
            $table->id();
            $table->string('asset_code', 64);
            $table->text('status');
            $table->timestampTz('status_changed_at');
            $table->timestampTz('retired_at')->nullable();
            $table->timestampTz('created_at');
            $table->timestampTz('updated_at');

            $table->unique(
                'asset_code',
                'mobile_carts_asset_code_unique'
            );
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.mobile_carts
                ADD CONSTRAINT mobile_carts_asset_code_format_check
                    CHECK (
                        char_length(asset_code) <= 64
                        AND asset_code = btrim(asset_code)
                        AND asset_code ~ '^[A-Z0-9]+(-[A-Z0-9]+)*$'
                    ),
                ADD CONSTRAINT mobile_carts_status_check
                    CHECK (status IN ('in_service', 'maintenance', 'retired')),
                ADD CONSTRAINT mobile_carts_retired_at_consistency_check
                    CHECK (
                        (status = 'retired' AND retired_at IS NOT NULL)
                        OR
                        (status IN ('in_service', 'maintenance') AND retired_at IS NULL)
                    )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.mobile_carts_enforce_lifecycle()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status IS DISTINCT FROM 'in_service' THEN
                        RAISE EXCEPTION
                            'new mobile carts must start as in_service'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'mobile_carts_lifecycle_initial_status_violation';
                    END IF;

                    IF NEW.retired_at IS NOT NULL THEN
                        RAISE EXCEPTION
                            'new mobile carts must not have retired_at'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'mobile_carts_lifecycle_initial_retired_at_violation';
                    END IF;

                    IF NEW.status_changed_at IS DISTINCT FROM NEW.created_at THEN
                        RAISE EXCEPTION
                            'status_changed_at must equal created_at on insertion'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'mobile_carts_lifecycle_initial_status_changed_at_violation';
                    END IF;

                    RETURN NEW;
                END IF;

                IF NEW.asset_code IS DISTINCT FROM OLD.asset_code THEN
                    RAISE EXCEPTION
                        'asset_code is immutable'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'mobile_carts_asset_code_immutable';
                END IF;

                IF OLD.status = 'retired'
                    AND NEW.status IS DISTINCT FROM 'retired' THEN
                    RAISE EXCEPTION
                        'retired mobile carts cannot be reopened'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'mobile_carts_retired_status_terminal';
                END IF;

                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    IF NOT (
                        (OLD.status = 'in_service'
                            AND NEW.status IN ('maintenance', 'retired'))
                        OR
                        (OLD.status = 'maintenance'
                            AND NEW.status IN ('in_service', 'retired'))
                    ) THEN
                        RAISE EXCEPTION
                            'invalid mobile cart status transition'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'mobile_carts_lifecycle_transition_check';
                    END IF;

                    IF NEW.status_changed_at IS NULL
                        OR NEW.status_changed_at IS NOT DISTINCT FROM OLD.status_changed_at THEN
                        RAISE EXCEPTION
                            'status_changed_at must be supplied for each status transition'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'mobile_carts_status_changed_at_transition_check';
                    END IF;

                    IF NEW.status = 'retired' AND NEW.retired_at IS NULL THEN
                        RAISE EXCEPTION
                            'retiring a mobile cart requires an application-supplied retired_at'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'mobile_carts_retired_at_transition_check';
                    END IF;
                ELSE
                    IF NEW.status_changed_at IS DISTINCT FROM OLD.status_changed_at THEN
                        RAISE EXCEPTION
                            'status_changed_at may change only with a status transition'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'mobile_carts_status_changed_at_immutable_without_transition';
                    END IF;

                    IF NEW.retired_at IS DISTINCT FROM OLD.retired_at THEN
                        RAISE EXCEPTION
                            'retired_at cannot change after it is set'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'mobile_carts_retired_at_immutable';
                    END IF;
                END IF;

                IF OLD.retired_at IS NOT NULL
                    AND NEW.retired_at IS DISTINCT FROM OLD.retired_at THEN
                    RAISE EXCEPTION
                        'retired_at cannot change after retirement'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'mobile_carts_retired_at_immutable';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER mobile_carts_lifecycle_before_write
            BEFORE INSERT OR UPDATE ON public.mobile_carts
            FOR EACH ROW
            EXECUTE FUNCTION public.mobile_carts_enforce_lifecycle()
            SQL);

        DB::statement(
            'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.mobile_carts TO shawarma_app'
        );

        DB::statement(
            'GRANT USAGE ON SEQUENCE public.mobile_carts_id_seq TO shawarma_app'
        );
    }

    public function down(): void
    {
        DB::statement(
            'DROP TRIGGER IF EXISTS mobile_carts_lifecycle_before_write ON public.mobile_carts'
        );

        DB::statement(
            'DROP FUNCTION IF EXISTS public.mobile_carts_enforce_lifecycle()'
        );

        Schema::dropIfExists('mobile_carts');
    }
};
