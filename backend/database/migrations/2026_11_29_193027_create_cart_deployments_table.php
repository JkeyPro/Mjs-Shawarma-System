<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cart_deployments', function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('mobile_cart_id');
            $table->bigInteger('location_id');
            $table->text('status');
            $table->timestampTz('scheduled_start_at');
            $table->timestampTz('scheduled_end_at');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampTz('created_at');
            $table->timestampTz('updated_at');

            $table->foreign(
                'mobile_cart_id',
                'cart_deployments_mobile_cart_id_foreign'
            )
                ->references('id')
                ->on('mobile_carts')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->foreign(
                'location_id',
                'cart_deployments_location_id_foreign'
            )
                ->references('id')
                ->on('locations')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->index(
                'location_id',
                'cart_deployments_location_id_index'
            );
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.cart_deployments
                ADD COLUMN effective_period tstzrange
                    GENERATED ALWAYS AS (
                        CASE status
                            WHEN 'planned' THEN
                                tstzrange(scheduled_start_at, scheduled_end_at, '[)')
                            WHEN 'active' THEN
                                tstzrange(started_at, scheduled_end_at, '[)')
                            WHEN 'closed' THEN
                                tstzrange(started_at, closed_at, '[)')
                            WHEN 'cancelled' THEN
                                'empty'::tstzrange
                        END
                    ) STORED NOT NULL
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE public.cart_deployments
                ADD CONSTRAINT cart_deployments_status_check
                    CHECK (status IN ('planned', 'active', 'closed', 'cancelled')),
                ADD CONSTRAINT cart_deployments_scheduled_period_check
                    CHECK (scheduled_start_at < scheduled_end_at),
                ADD CONSTRAINT cart_deployments_lifecycle_timestamps_check
                    CHECK (
                        (
                            status = 'planned'
                            AND started_at IS NULL
                            AND closed_at IS NULL
                            AND cancelled_at IS NULL
                        )
                        OR
                        (
                            status = 'active'
                            AND started_at IS NOT NULL
                            AND started_at < scheduled_end_at
                            AND closed_at IS NULL
                            AND cancelled_at IS NULL
                        )
                        OR
                        (
                            status = 'closed'
                            AND started_at IS NOT NULL
                            AND closed_at IS NOT NULL
                            AND started_at < closed_at
                            AND closed_at <= scheduled_end_at
                            AND cancelled_at IS NULL
                        )
                        OR
                        (
                            status = 'cancelled'
                            AND started_at IS NULL
                            AND closed_at IS NULL
                            AND cancelled_at IS NOT NULL
                        )
                    )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE public.cart_deployments
                ADD CONSTRAINT cart_deployments_mobile_cart_effective_period_excl
                EXCLUDE USING gist (
                    mobile_cart_id WITH =,
                    effective_period WITH &&
                )
                DEFERRABLE INITIALLY DEFERRED
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.cart_deployments_enforce_lifecycle()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            DECLARE
                mobile_cart_status TEXT;
                location_status TEXT;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status IS DISTINCT FROM 'planned' THEN
                        RAISE EXCEPTION
                            'new cart deployments must start as planned'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'cart_deployments_lifecycle_initial_status_violation';
                    END IF;

                    IF NEW.started_at IS NOT NULL
                        OR NEW.closed_at IS NOT NULL
                        OR NEW.cancelled_at IS NOT NULL THEN
                        RAISE EXCEPTION
                            'new cart deployments cannot have actual lifecycle timestamps'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'cart_deployments_lifecycle_initial_timestamps_violation';
                    END IF;

                    RETURN NEW;
                END IF;

                IF OLD.status = 'planned' THEN
                    IF NEW.status = 'planned' THEN
                        IF NEW.started_at IS NOT NULL
                            OR NEW.closed_at IS NOT NULL
                            OR NEW.cancelled_at IS NOT NULL THEN
                            RAISE EXCEPTION
                                'planned deployments cannot have actual lifecycle timestamps'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_planned_timestamps_violation';
                        END IF;

                        RETURN NEW;
                    END IF;

                    IF NEW.status = 'active' THEN
                        IF NEW.mobile_cart_id IS DISTINCT FROM OLD.mobile_cart_id
                            OR NEW.location_id IS DISTINCT FROM OLD.location_id
                            OR NEW.scheduled_start_at IS DISTINCT FROM OLD.scheduled_start_at
                            OR NEW.scheduled_end_at IS DISTINCT FROM OLD.scheduled_end_at THEN
                            RAISE EXCEPTION
                                'assignments and schedule must be finalized before activation'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_activation_schedule_immutable';
                        END IF;

                        IF NEW.started_at IS NULL THEN
                            RAISE EXCEPTION
                                'activating a deployment requires an application-supplied started_at'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_started_at_required';
                        END IF;

                        IF NEW.closed_at IS NOT NULL OR NEW.cancelled_at IS NOT NULL THEN
                            RAISE EXCEPTION
                                'activation cannot set closed_at or cancelled_at'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_activation_timestamps_invalid';
                        END IF;

                        SELECT status
                        INTO mobile_cart_status
                        FROM public.mobile_carts
                        WHERE id = NEW.mobile_cart_id;

                        IF mobile_cart_status IS DISTINCT FROM 'in_service' THEN
                            RAISE EXCEPTION
                                'deployment activation requires an in_service mobile cart'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_activation_mobile_cart_status';
                        END IF;

                        SELECT status
                        INTO location_status
                        FROM public.locations
                        WHERE id = NEW.location_id;

                        IF location_status IS DISTINCT FROM 'active' THEN
                            RAISE EXCEPTION
                                'deployment activation requires an active location'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_activation_location_status';
                        END IF;

                        RETURN NEW;
                    END IF;

                    IF NEW.status = 'cancelled' THEN
                        IF NEW.mobile_cart_id IS DISTINCT FROM OLD.mobile_cart_id
                            OR NEW.location_id IS DISTINCT FROM OLD.location_id
                            OR NEW.scheduled_start_at IS DISTINCT FROM OLD.scheduled_start_at
                            OR NEW.scheduled_end_at IS DISTINCT FROM OLD.scheduled_end_at THEN
                            RAISE EXCEPTION
                                'assignments and schedule cannot change while cancelling'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_cancellation_schedule_immutable';
                        END IF;

                        IF NEW.cancelled_at IS NULL
                            OR NEW.started_at IS NOT NULL
                            OR NEW.closed_at IS NOT NULL THEN
                            RAISE EXCEPTION
                                'cancelling a deployment requires cancelled_at and no other actual timestamps'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_cancelled_at_required';
                        END IF;

                        RETURN NEW;
                    END IF;

                    RAISE EXCEPTION
                        'invalid transition from planned deployment'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'cart_deployments_lifecycle_transition_check';
                END IF;

                IF OLD.status = 'active' THEN
                    IF NEW.mobile_cart_id IS DISTINCT FROM OLD.mobile_cart_id
                        OR NEW.location_id IS DISTINCT FROM OLD.location_id
                        OR NEW.scheduled_start_at IS DISTINCT FROM OLD.scheduled_start_at
                        OR NEW.started_at IS DISTINCT FROM OLD.started_at
                        OR NEW.cancelled_at IS DISTINCT FROM OLD.cancelled_at THEN
                        RAISE EXCEPTION
                            'active deployment assignments and start time are immutable'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'cart_deployments_active_fields_immutable';
                    END IF;

                    IF NEW.scheduled_end_at < OLD.scheduled_end_at THEN
                        RAISE EXCEPTION
                            'active deployments cannot be shortened'
                            USING ERRCODE = '23514',
                                  CONSTRAINT = 'cart_deployments_active_period_cannot_shorten';
                    END IF;

                    IF NEW.status = 'active' THEN
                        IF NEW.closed_at IS NOT NULL THEN
                            RAISE EXCEPTION
                                'active deployments cannot have closed_at'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_active_closed_at_invalid';
                        END IF;

                        RETURN NEW;
                    END IF;

                    IF NEW.status = 'closed' THEN
                        IF NEW.scheduled_end_at IS DISTINCT FROM OLD.scheduled_end_at THEN
                            RAISE EXCEPTION
                                'extend an active deployment before closing it'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_close_schedule_immutable';
                        END IF;

                        IF NEW.closed_at IS NULL OR NEW.cancelled_at IS NOT NULL THEN
                            RAISE EXCEPTION
                                'closing a deployment requires closed_at'
                                USING ERRCODE = '23514',
                                      CONSTRAINT = 'cart_deployments_closed_at_required';
                        END IF;

                        RETURN NEW;
                    END IF;

                    RAISE EXCEPTION
                        'invalid transition from active deployment'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'cart_deployments_lifecycle_transition_check';
                END IF;

                IF NEW.status IS DISTINCT FROM OLD.status
                    OR NEW.mobile_cart_id IS DISTINCT FROM OLD.mobile_cart_id
                    OR NEW.location_id IS DISTINCT FROM OLD.location_id
                    OR NEW.scheduled_start_at IS DISTINCT FROM OLD.scheduled_start_at
                    OR NEW.scheduled_end_at IS DISTINCT FROM OLD.scheduled_end_at
                    OR NEW.started_at IS DISTINCT FROM OLD.started_at
                    OR NEW.closed_at IS DISTINCT FROM OLD.closed_at
                    OR NEW.cancelled_at IS DISTINCT FROM OLD.cancelled_at THEN
                    RAISE EXCEPTION
                        'closed and cancelled deployments are terminal'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'cart_deployments_terminal_fields_immutable';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.mobile_carts_guard_deployments()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status
                    AND NEW.status IN ('maintenance', 'retired')
                    AND EXISTS (
                        SELECT 1
                        FROM public.cart_deployments
                        WHERE mobile_cart_id = OLD.id
                          AND status IN ('planned', 'active')
                    ) THEN
                    RAISE EXCEPTION
                        'mobile carts with planned or active deployments cannot enter maintenance or be retired'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'mobile_carts_deployment_lifecycle_guard';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.locations_guard_deployments()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF OLD.status IS DISTINCT FROM 'closed'
                    AND NEW.status = 'closed'
                    AND EXISTS (
                        SELECT 1
                        FROM public.cart_deployments
                        WHERE location_id = OLD.id
                          AND status IN ('planned', 'active')
                    ) THEN
                    RAISE EXCEPTION
                        'locations with planned or active deployments cannot be closed'
                        USING ERRCODE = '23514',
                              CONSTRAINT = 'locations_deployment_lifecycle_guard';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER cart_deployments_lifecycle_before_write
            BEFORE INSERT OR UPDATE ON public.cart_deployments
            FOR EACH ROW
            EXECUTE FUNCTION public.cart_deployments_enforce_lifecycle()
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER mobile_carts_deployment_guard_before_write
            BEFORE UPDATE OF status ON public.mobile_carts
            FOR EACH ROW
            EXECUTE FUNCTION public.mobile_carts_guard_deployments()
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER locations_deployment_guard_before_write
            BEFORE UPDATE OF status ON public.locations
            FOR EACH ROW
            EXECUTE FUNCTION public.locations_guard_deployments()
            SQL);

        DB::statement(
            'GRANT SELECT, INSERT, UPDATE ON TABLE public.cart_deployments TO shawarma_app'
        );

        DB::statement(
            'GRANT USAGE ON SEQUENCE public.cart_deployments_id_seq TO shawarma_app'
        );
    }

    public function down(): void
    {
        DB::statement(
            'DROP TRIGGER IF EXISTS locations_deployment_guard_before_write ON public.locations'
        );

        DB::statement(
            'DROP TRIGGER IF EXISTS mobile_carts_deployment_guard_before_write ON public.mobile_carts'
        );

        DB::statement(
            'DROP TRIGGER IF EXISTS cart_deployments_lifecycle_before_write ON public.cart_deployments'
        );

        DB::statement(
            'DROP FUNCTION IF EXISTS public.locations_guard_deployments()'
        );

        DB::statement(
            'DROP FUNCTION IF EXISTS public.mobile_carts_guard_deployments()'
        );

        DB::statement(
            'DROP FUNCTION IF EXISTS public.cart_deployments_enforce_lifecycle()'
        );

        Schema::dropIfExists('cart_deployments');
    }
};
