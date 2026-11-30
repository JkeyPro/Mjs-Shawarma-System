<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->smallInteger('attempt_number');
            $table->text('outcome')->nullable();
            $table->text('failure_reason')->nullable();
            $table->foreignId('recorded_by_employee_id')->nullable();
            $table->timestampTz('recorded_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['order_id', 'attempt_number']);
            $table->unique(['id', 'order_id']);
            $table->foreign('order_id')
                ->references('id')
                ->on('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('recorded_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.delivery_attempts
             ADD CONSTRAINT delivery_attempts_number_check
                 CHECK (attempt_number BETWEEN 1 AND 2),
             ADD CONSTRAINT delivery_attempts_outcome_check
                 CHECK (
                     (outcome IS NULL AND failure_reason IS NULL
                      AND recorded_by_employee_id IS NULL AND recorded_at IS NULL)
                     OR
                     (outcome = 'successful' AND failure_reason IS NULL
                      AND recorded_by_employee_id IS NOT NULL AND recorded_at IS NOT NULL)
                     OR
                     (outcome = 'failed' AND failure_reason IS NOT NULL
                      AND btrim(failure_reason) <> ''
                      AND recorded_by_employee_id IS NOT NULL AND recorded_at IS NOT NULL)
                 )"
        );

        Schema::create('delivery_contractor_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_attempt_id')->unique();
            $table->foreignId('order_id');
            $table->string('contractor_full_name', 150);
            $table->string('contractor_mobile_number', 32);
            $table->string('vehicle_type', 64)->nullable();
            $table->string('vehicle_plate_number', 32)->nullable();
            $table->foreignId('assigning_employee_id');
            $table->timestampTz('assigned_at')->useCurrent();
            $table->foreignId('pickup_recorded_by_employee_id')->nullable();
            $table->timestampTz('pickup_recorded_at')->nullable();
            $table->foreign(['delivery_attempt_id', 'order_id'])
                ->references(['id', 'order_id'])
                ->on('delivery_attempts')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('assigning_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('pickup_recorded_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.delivery_contractor_assignments
             ADD CONSTRAINT delivery_contractor_assignment_name_check
                 CHECK (btrim(contractor_full_name) <> ''),
             ADD CONSTRAINT delivery_contractor_assignment_mobile_check
                 CHECK (btrim(contractor_mobile_number) <> ''),
             ADD CONSTRAINT delivery_contractor_pickup_check
                 CHECK (
                     (pickup_recorded_by_employee_id IS NULL AND pickup_recorded_at IS NULL)
                     OR
                     (pickup_recorded_by_employee_id IS NOT NULL AND pickup_recorded_at IS NOT NULL)
                 )"
        );

        Schema::create('delivery_verifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->foreignId('delivery_attempt_id');
            $table->text('verification_type');
            $table->string('contact_method', 64)->nullable();
            $table->foreignId('recorded_by_employee_id');
            $table->timestampTz('recorded_at')->useCurrent();
            $table->foreign(['delivery_attempt_id', 'order_id'])
                ->references(['id', 'order_id'])
                ->on('delivery_attempts')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('recorded_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.delivery_verifications
             ADD CONSTRAINT delivery_verification_type_check
                 CHECK (
                     (verification_type = 'customer_confirmed'
                      AND contact_method IS NOT NULL AND btrim(contact_method) <> '')
                     OR
                     (verification_type = 'proof_provided' AND contact_method IS NULL)
                 )"
        );

        Schema::create('delivery_verification_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_verification_id')->unique();
            $table->foreignId('manager_employee_id');
            $table->text('decision');
            $table->text('reason')->nullable();
            $table->timestampTz('decided_at')->useCurrent();
            $table->foreign('delivery_verification_id')
                ->references('id')
                ->on('delivery_verifications')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('manager_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.delivery_verification_reviews
             ADD CONSTRAINT delivery_verification_review_decision_check
                 CHECK (
                     decision IN ('approved', 'rejected')
                     AND (decision <> 'rejected' OR (reason IS NOT NULL AND btrim(reason) <> ''))
                 )"
        );

        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recipient_user_id');
            $table->text('recipient_type');
            $table->foreignId('location_id')->nullable();
            $table->foreignId('order_id')->nullable();
            $table->string('type', 64);
            $table->string('title', 150);
            $table->text('body');
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('recipient_user_id')
                ->references('id')
                ->on('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('location_id')
                ->references('id')
                ->on('locations')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('order_id')
                ->references('id')
                ->on('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.notifications
             ADD CONSTRAINT notifications_recipient_type_check
                 CHECK (
                     (recipient_type = 'customer' AND location_id IS NULL)
                     OR
                     (recipient_type = 'staff' AND location_id IS NOT NULL)
                 ),
             ADD CONSTRAINT notifications_content_not_blank_check
                 CHECK (
                     btrim(type) <> '' AND btrim(title) <> '' AND btrim(body) <> ''
                 )"
        );
        DB::statement(
            'CREATE INDEX notifications_recipient_read_created_index
             ON public.notifications (recipient_user_id, read_at, created_at DESC)'
        );
        DB::statement(
            'CREATE INDEX notifications_order_index ON public.notifications (order_id)'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.delivery_attempts_preserve_history()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'delivery attempt history is immutable'
                        USING ERRCODE = '23514';
                END IF;

                IF NEW.order_id IS DISTINCT FROM OLD.order_id
                   OR NEW.attempt_number IS DISTINCT FROM OLD.attempt_number
                   OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'delivery attempt identity is immutable'
                        USING ERRCODE = '23514';
                END IF;

                IF OLD.outcome IS NOT NULL THEN
                    RAISE EXCEPTION 'reported delivery attempts are immutable'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER delivery_attempts_history_before_write
            BEFORE UPDATE OR DELETE ON public.delivery_attempts
            FOR EACH ROW EXECUTE FUNCTION public.delivery_attempts_preserve_history()
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.delivery_assignments_preserve_history()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'delivery contractor assignments are immutable'
                        USING ERRCODE = '23514';
                END IF;

                IF NEW.delivery_attempt_id IS DISTINCT FROM OLD.delivery_attempt_id
                   OR NEW.order_id IS DISTINCT FROM OLD.order_id
                   OR NEW.contractor_full_name IS DISTINCT FROM OLD.contractor_full_name
                   OR NEW.contractor_mobile_number IS DISTINCT FROM OLD.contractor_mobile_number
                   OR NEW.vehicle_type IS DISTINCT FROM OLD.vehicle_type
                   OR NEW.vehicle_plate_number IS DISTINCT FROM OLD.vehicle_plate_number
                   OR NEW.assigning_employee_id IS DISTINCT FROM OLD.assigning_employee_id
                   OR NEW.assigned_at IS DISTINCT FROM OLD.assigned_at THEN
                    RAISE EXCEPTION 'contractor assignment details are immutable'
                        USING ERRCODE = '23514';
                END IF;

                IF OLD.pickup_recorded_at IS NOT NULL
                   OR OLD.pickup_recorded_by_employee_id IS NOT NULL THEN
                    RAISE EXCEPTION 'contractor pickup history is immutable'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER delivery_assignments_history_before_write
            BEFORE UPDATE OR DELETE ON public.delivery_contractor_assignments
            FOR EACH ROW EXECUTE FUNCTION public.delivery_assignments_preserve_history()
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.delivery_verifications_are_immutable()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                RAISE EXCEPTION 'delivery verification history is immutable'
                    USING ERRCODE = '23514';
            END;
            $function$
            SQL);
        foreach (['delivery_verifications', 'delivery_verification_reviews'] as $table) {
            DB::statement(
                "CREATE TRIGGER {$table}_immutable_before_update
                 BEFORE UPDATE ON public.{$table}
                 FOR EACH ROW EXECUTE FUNCTION public.delivery_verifications_are_immutable()"
            );
            DB::statement(
                "CREATE TRIGGER {$table}_immutable_before_delete
                 BEFORE DELETE ON public.{$table}
                 FOR EACH ROW EXECUTE FUNCTION public.delivery_verifications_are_immutable()"
            );
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.notifications_preserve_history()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'notification history cannot be deleted'
                        USING ERRCODE = '23514';
                END IF;

                IF NEW.recipient_user_id IS DISTINCT FROM OLD.recipient_user_id
                   OR NEW.recipient_type IS DISTINCT FROM OLD.recipient_type
                   OR NEW.location_id IS DISTINCT FROM OLD.location_id
                   OR NEW.order_id IS DISTINCT FROM OLD.order_id
                   OR NEW.type IS DISTINCT FROM OLD.type
                   OR NEW.title IS DISTINCT FROM OLD.title
                   OR NEW.body IS DISTINCT FROM OLD.body
                   OR NEW.created_at IS DISTINCT FROM OLD.created_at
                   OR (OLD.read_at IS NOT NULL AND NEW.read_at IS DISTINCT FROM OLD.read_at) THEN
                    RAISE EXCEPTION 'notification content and read history are immutable'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER notifications_preserve_history_before_write
            BEFORE UPDATE OR DELETE ON public.notifications
            FOR EACH ROW EXECUTE FUNCTION public.notifications_preserve_history()
            SQL);

        foreach ([
            'delivery_attempts',
            'delivery_contractor_assignments',
            'delivery_verifications',
            'delivery_verification_reviews',
            'notifications',
        ] as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE ON TABLE public.{$table} TO shawarma_app"
            );
        }
        foreach ([
            'delivery_attempts',
            'delivery_contractor_assignments',
            'delivery_verifications',
            'delivery_verification_reviews',
            'notifications',
        ] as $table) {
            DB::statement(
                "GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO shawarma_app"
            );
        }
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS notifications_preserve_history_before_write ON public.notifications');
        DB::statement('DROP TRIGGER IF EXISTS delivery_verifications_immutable_before_update ON public.delivery_verifications');
        DB::statement('DROP TRIGGER IF EXISTS delivery_verifications_immutable_before_delete ON public.delivery_verifications');
        DB::statement('DROP TRIGGER IF EXISTS delivery_verification_reviews_immutable_before_update ON public.delivery_verification_reviews');
        DB::statement('DROP TRIGGER IF EXISTS delivery_verification_reviews_immutable_before_delete ON public.delivery_verification_reviews');
        DB::statement('DROP TRIGGER IF EXISTS delivery_assignments_history_before_write ON public.delivery_contractor_assignments');
        DB::statement('DROP TRIGGER IF EXISTS delivery_attempts_history_before_write ON public.delivery_attempts');

        Schema::dropIfExists('notifications');
        Schema::dropIfExists('delivery_verification_reviews');
        Schema::dropIfExists('delivery_verifications');
        Schema::dropIfExists('delivery_contractor_assignments');
        Schema::dropIfExists('delivery_attempts');

        DB::statement('DROP FUNCTION IF EXISTS public.notifications_preserve_history()');
        DB::statement('DROP FUNCTION IF EXISTS public.delivery_verifications_are_immutable()');
        DB::statement('DROP FUNCTION IF EXISTS public.delivery_assignments_preserve_history()');
        DB::statement('DROP FUNCTION IF EXISTS public.delivery_attempts_preserve_history()');
    }
};
