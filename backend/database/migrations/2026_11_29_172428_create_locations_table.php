<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('locations', function (Blueprint $table): void {
            $table->id();
            $table->string('location_code', 64);
            $table->string('name', 150);
            $table->text('location_type');
            $table->text('status');
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('created_at');
            $table->timestampTz('updated_at');

            $table->unique(
                'location_code',
                'locations_location_code_unique'
            );
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.locations
                ADD CONSTRAINT locations_location_code_format_check
                    CHECK (
                        char_length(location_code) <= 64
                        AND location_code ~ '^[A-Z0-9]+(-[A-Z0-9]+)*$'
                    ),
                ADD CONSTRAINT locations_name_not_blank_check
                    CHECK (name ~ '[^[:space:]]'),
                ADD CONSTRAINT locations_location_type_check
                    CHECK (location_type IN ('permanent_branch', 'temporary_event')),
                ADD CONSTRAINT locations_status_check
                    CHECK (status IN ('active', 'closed')),
                ADD CONSTRAINT locations_closed_at_consistency_check
                    CHECK (
                        (status = 'active' AND closed_at IS NULL)
                        OR
                        (status = 'closed' AND closed_at IS NOT NULL)
                    )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.locations_enforce_lifecycle()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status IS DISTINCT FROM 'active' THEN
                        RAISE EXCEPTION
                            'new locations must start as active'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'locations_lifecycle_initial_status_violation';
                    END IF;

                    IF NEW.closed_at IS NOT NULL THEN
                        RAISE EXCEPTION
                            'new locations must not have closed_at'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'locations_lifecycle_initial_closed_at_violation';
                    END IF;

                    RETURN NEW;
                END IF;

                IF NEW.location_code IS DISTINCT FROM OLD.location_code THEN
                    RAISE EXCEPTION
                        'location_code is immutable'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'locations_location_code_immutable';
                END IF;

                IF NEW.location_type IS DISTINCT FROM OLD.location_type THEN
                    RAISE EXCEPTION
                        'location_type is immutable'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'locations_location_type_immutable';
                END IF;

                IF OLD.status = 'closed' THEN
                    IF NEW.status IS DISTINCT FROM 'closed' THEN
                        RAISE EXCEPTION
                            'closed locations cannot be reopened'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'locations_closed_status_terminal';
                    END IF;

                    IF NEW.closed_at IS DISTINCT FROM OLD.closed_at THEN
                        RAISE EXCEPTION
                            'closed_at cannot change after closure'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'locations_closed_at_immutable';
                    END IF;

                    RETURN NEW;
                END IF;

                IF NEW.status = 'active' THEN
                    IF NEW.closed_at IS NOT NULL THEN
                        RAISE EXCEPTION
                            'active locations must not have closed_at'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'locations_closed_at_consistency_check';
                    END IF;
                ELSIF NEW.status = 'closed' THEN
                    IF NEW.closed_at IS NULL THEN
                        RAISE EXCEPTION
                            'closing a location requires an application-supplied closed_at'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'locations_closed_at_consistency_check';
                    END IF;
                ELSE
                    RAISE EXCEPTION
                        'invalid location status transition'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'locations_lifecycle_transition_check';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER locations_lifecycle_before_write
            BEFORE INSERT OR UPDATE ON public.locations
            FOR EACH ROW
            EXECUTE FUNCTION public.locations_enforce_lifecycle()
            SQL);

        DB::statement(
            'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.locations TO shawarma_app'
        );

        DB::statement(
            'GRANT USAGE, SELECT ON SEQUENCE public.locations_id_seq TO shawarma_app'
        );
    }

    public function down(): void
    {
        DB::statement(
            'DROP TRIGGER IF EXISTS locations_lifecycle_before_write ON public.locations'
        );

        DB::statement(
            'DROP FUNCTION IF EXISTS public.locations_enforce_lifecycle()'
        );

        Schema::dropIfExists('locations');
    }
};
