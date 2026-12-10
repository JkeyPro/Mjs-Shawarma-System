<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('app_settings')->insertOrIgnore([
            'key' => 'gcash_payment_deadline_minutes',
            'value' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::statement(
            'ALTER TABLE public.payments
             ADD CONSTRAINT payments_id_order_unique UNIQUE (id, order_id)'
        );

        Schema::create('refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_id');
            $table->foreignId('order_id');
            $table->text('status')->default('requested');
            $table->decimal('amount', 12, 2);
            $table->text('reason');
            $table->foreignId('requested_by_employee_id');
            $table->timestampTz('requested_at')->useCurrent();
            $table->foreignId('reviewed_by_employee_id')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampTz('processing_started_at')->nullable();
            $table->timestampTz('refunded_at')->nullable();
            $table->string('actual_gcash_refund_reference', 128)->nullable();
            $table->text('completion_evidence_metadata')->nullable();
            $table->foreignId('completed_by_employee_id')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign(['payment_id', 'order_id'])
                ->references(['id', 'order_id'])
                ->on('payments')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('order_id')
                ->references('id')
                ->on('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('requested_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('reviewed_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('completed_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.refunds
             ADD CONSTRAINT refunds_status_check
                 CHECK (status IN ('requested', 'approved', 'rejected', 'processing', 'refunded', 'failed')),
             ADD CONSTRAINT refunds_amount_positive_check CHECK (amount > 0),
             ADD CONSTRAINT refunds_reason_not_blank_check CHECK (btrim(reason) <> ''),
             ADD CONSTRAINT refunds_completion_check
                 CHECK (
                     (status = 'refunded'
                      AND refunded_at IS NOT NULL
                      AND actual_gcash_refund_reference IS NOT NULL
                      AND btrim(actual_gcash_refund_reference) <> ''
                      AND completion_evidence_metadata IS NOT NULL
                      AND btrim(completion_evidence_metadata) <> ''
                      AND completed_by_employee_id IS NOT NULL)
                     OR status <> 'refunded'
                 ),
             ADD CONSTRAINT refunds_failure_check
                 CHECK (
                     (status = 'failed'
                      AND failed_at IS NOT NULL
                      AND failure_reason IS NOT NULL
                      AND btrim(failure_reason) <> '')
                     OR status <> 'failed'
                 )"
        );
        DB::statement(
            'CREATE UNIQUE INDEX refunds_actual_reference_unique
             ON public.refunds (upper(btrim(actual_gcash_refund_reference)))
             WHERE actual_gcash_refund_reference IS NOT NULL'
        );
        DB::statement(
            'CREATE INDEX refunds_payment_status_index ON public.refunds (payment_id, status)'
        );

        Schema::create('refund_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('refund_id');
            $table->text('from_status')->nullable();
            $table->text('to_status');
            $table->foreignId('actor_employee_id');
            $table->text('reason')->nullable();
            $table->jsonb('event_metadata')->nullable();
            $table->timestampTz('occurred_at')->useCurrent();
            $table->foreign('refund_id')
                ->references('id')
                ->on('refunds')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('actor_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.refunds_enforce_gcash_and_lifecycle()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            DECLARE
                v_payment_method text;
                v_original_amount numeric(12,2);
                v_completed_total numeric(12,2);
            BEGIN
                SELECT payments.method, payments.original_amount
                  INTO v_payment_method, v_original_amount
                  FROM public.payments AS payments
                 WHERE payments.id = NEW.payment_id
                   AND payments.order_id = NEW.order_id
                 FOR UPDATE;

                IF v_payment_method IS DISTINCT FROM 'gcash' THEN
                    RAISE EXCEPTION 'COD refunds are unsupported'
                        USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'UPDATE' THEN
                    IF NEW.payment_id IS DISTINCT FROM OLD.payment_id
                       OR NEW.order_id IS DISTINCT FROM OLD.order_id
                       OR NEW.amount IS DISTINCT FROM OLD.amount
                       OR NEW.reason IS DISTINCT FROM OLD.reason
                       OR NEW.requested_by_employee_id IS DISTINCT FROM OLD.requested_by_employee_id
                       OR NEW.requested_at IS DISTINCT FROM OLD.requested_at
                       OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                        RAISE EXCEPTION 'refund request details are immutable'
                            USING ERRCODE = '23514';
                    END IF;

                    IF NEW.status IS DISTINCT FROM OLD.status
                       AND NOT (
                           (OLD.status = 'requested' AND NEW.status IN ('approved', 'rejected'))
                           OR (OLD.status = 'approved' AND NEW.status = 'processing')
                           OR (OLD.status = 'processing' AND NEW.status IN ('refunded', 'failed'))
                       ) THEN
                        RAISE EXCEPTION 'invalid refund status transition'
                            USING ERRCODE = '23514';
                    END IF;

                    IF OLD.status = 'refunded' THEN
                        RAISE EXCEPTION 'completed refund records are immutable'
                            USING ERRCODE = '23514';
                    END IF;
                END IF;

                IF NEW.status = 'refunded' THEN
                    SELECT COALESCE(sum(amount), 0)
                      INTO v_completed_total
                      FROM public.refunds
                     WHERE payment_id = NEW.payment_id
                       AND status = 'refunded'
                       AND id IS DISTINCT FROM NEW.id;
                    IF v_completed_total + NEW.amount > v_original_amount THEN
                        RAISE EXCEPTION 'completed refunds exceed the original payment'
                            USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER refunds_enforce_gcash_before_write
            BEFORE INSERT OR UPDATE ON public.refunds
            FOR EACH ROW EXECUTE FUNCTION public.refunds_enforce_gcash_and_lifecycle()
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.refund_events_are_immutable()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                RAISE EXCEPTION 'refund event history is immutable'
                    USING ERRCODE = '23514';
            END;
            $function$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER refund_events_immutable_before_update
            BEFORE UPDATE ON public.refund_events
            FOR EACH ROW EXECUTE FUNCTION public.refund_events_are_immutable()
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER refund_events_immutable_before_delete
            BEFORE DELETE ON public.refund_events
            FOR EACH ROW EXECUTE FUNCTION public.refund_events_are_immutable()
            SQL);

        DB::statement(
            'CREATE OR REPLACE FUNCTION public.order_status_transition_guard()
             RETURNS trigger
             LANGUAGE plpgsql
             AS $function$
             BEGIN
                 IF NEW.status IS DISTINCT FROM OLD.status
                    AND NOT (
                        (OLD.status = \'pending_payment\' AND NEW.status IN (\'confirmed\', \'cancelled\', \'expired\'))
                        OR (OLD.status = \'confirmed\' AND NEW.status IN (\'preparing\', \'cancelled\'))
                        OR (OLD.status = \'preparing\' AND NEW.status = \'ready\')
                        OR (OLD.status = \'ready\' AND NEW.status = \'out_for_delivery\')
                        OR (OLD.status = \'out_for_delivery\' AND NEW.status IN (\'completed\', \'delivery_failed\'))
                        OR (OLD.status = \'delivery_failed\' AND NEW.status IN (\'ready\', \'cancelled\'))
                    ) THEN
                     RAISE EXCEPTION \'invalid order status transition\'
                         USING ERRCODE = \'23514\';
                 END IF;

                 RETURN NEW;
             END;
             $function$'
        );
        DB::statement(
            'CREATE TRIGGER orders_status_transition_before_update
             BEFORE UPDATE OF status ON public.orders
             FOR EACH ROW EXECUTE FUNCTION public.order_status_transition_guard()'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.order_history_is_immutable()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                RAISE EXCEPTION 'order history is immutable'
                    USING ERRCODE = '23514';
            END;
            $function$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER order_status_history_immutable_before_update
            BEFORE UPDATE ON public.order_status_history
            FOR EACH ROW EXECUTE FUNCTION public.order_history_is_immutable()
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER order_status_history_immutable_before_delete
            BEFORE DELETE ON public.order_status_history
            FOR EACH ROW EXECUTE FUNCTION public.order_history_is_immutable()
            SQL);
        foreach (['order_items'] as $table) {
            DB::statement(
                "CREATE TRIGGER {$table}_immutable_before_update
                 BEFORE UPDATE ON public.{$table}
                 FOR EACH ROW EXECUTE FUNCTION public.order_history_is_immutable()"
            );
            DB::statement(
                "CREATE TRIGGER {$table}_immutable_before_delete
                 BEFORE DELETE ON public.{$table}
                 FOR EACH ROW EXECUTE FUNCTION public.order_history_is_immutable()"
            );
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.orders_preserve_financial_snapshots()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                 IF NEW.order_number IS DISTINCT FROM OLD.order_number
                    OR NEW.customer_profile_id IS DISTINCT FROM OLD.customer_profile_id
                    OR NEW.customer_address_id IS DISTINCT FROM OLD.customer_address_id
                    OR NEW.gcash_deadline_at IS DISTINCT FROM OLD.gcash_deadline_at
                    OR NEW.submitted_at IS DISTINCT FROM OLD.submitted_at
                    OR NEW.subtotal_snapshot IS DISTINCT FROM OLD.subtotal_snapshot
                    OR NEW.product_discount_snapshot IS DISTINCT FROM OLD.product_discount_snapshot
                    OR NEW.delivery_fee_snapshot IS DISTINCT FROM OLD.delivery_fee_snapshot
                    OR NEW.free_delivery_discount_snapshot IS DISTINCT FROM OLD.free_delivery_discount_snapshot
                    OR NEW.final_total_snapshot IS DISTINCT FROM OLD.final_total_snapshot THEN
                     RAISE EXCEPTION 'order identity and financial snapshots are immutable'
                         USING ERRCODE = '23514';
                 END IF;

                 RETURN NEW;
            END;
            $function$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER orders_preserve_financial_snapshots_before_update
            BEFORE UPDATE ON public.orders
            FOR EACH ROW EXECUTE FUNCTION public.orders_preserve_financial_snapshots()
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.payments_preserve_history()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                 IF TG_OP = 'DELETE' THEN
                     RAISE EXCEPTION 'payment history cannot be deleted'
                         USING ERRCODE = '23514';
                 END IF;

                 IF NEW.order_id IS DISTINCT FROM OLD.order_id
                    OR NEW.method IS DISTINCT FROM OLD.method
                    OR NEW.original_amount IS DISTINCT FROM OLD.original_amount
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                     RAISE EXCEPTION 'payment identity and original amount are immutable'
                         USING ERRCODE = '23514';
                 END IF;

                 RETURN NEW;
            END;
            $function$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payments_preserve_history_before_write
            BEFORE UPDATE OR DELETE ON public.payments
            FOR EACH ROW EXECUTE FUNCTION public.payments_preserve_history()
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.payment_attempts_preserve_history()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                 IF TG_OP = 'DELETE' THEN
                     RAISE EXCEPTION 'payment attempt history cannot be deleted'
                         USING ERRCODE = '23514';
                 END IF;

                 IF NEW.payment_id IS DISTINCT FROM OLD.payment_id
                    OR NEW.order_id IS DISTINCT FROM OLD.order_id
                    OR NEW.method IS DISTINCT FROM OLD.method
                    OR NEW.submitted_amount IS DISTINCT FROM OLD.submitted_amount
                    OR NEW.gcash_reference IS DISTINCT FROM OLD.gcash_reference
                    OR NEW.evidence_metadata IS DISTINCT FROM OLD.evidence_metadata
                    OR NEW.submitted_by_customer_profile_id IS DISTINCT FROM OLD.submitted_by_customer_profile_id
                    OR NEW.submitted_at IS DISTINCT FROM OLD.submitted_at
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                     RAISE EXCEPTION 'payment attempt submission details are immutable'
                         USING ERRCODE = '23514';
                 END IF;

                 IF OLD.status IS DISTINCT FROM NEW.status
                    AND NOT (
                        (OLD.status = 'pending_verification'
                         AND NEW.status IN ('approved', 'rejected', 'cancelled'))
                        OR (OLD.status = 'rejected' AND NEW.status = 'cancelled')
                    ) THEN
                     RAISE EXCEPTION 'invalid payment attempt status transition'
                         USING ERRCODE = '23514';
                 END IF;

                 IF OLD.reviewed_at IS NOT NULL
                    AND (NEW.reviewed_by_employee_id IS DISTINCT FROM OLD.reviewed_by_employee_id
                     OR NEW.reviewed_location_id IS DISTINCT FROM OLD.reviewed_location_id
                     OR NEW.reviewed_at IS DISTINCT FROM OLD.reviewed_at
                     OR NEW.rejection_reason IS DISTINCT FROM OLD.rejection_reason) THEN
                     RAISE EXCEPTION 'payment attempt review history is immutable'
                         USING ERRCODE = '23514';
                 END IF;

                 IF OLD.status IN ('approved', 'cancelled')
                    AND (NEW.reviewed_by_employee_id IS DISTINCT FROM OLD.reviewed_by_employee_id
                     OR NEW.reviewed_location_id IS DISTINCT FROM OLD.reviewed_location_id
                     OR NEW.reviewed_at IS DISTINCT FROM OLD.reviewed_at
                     OR NEW.rejection_reason IS DISTINCT FROM OLD.rejection_reason) THEN
                     RAISE EXCEPTION 'terminal payment attempt history is immutable'
                         USING ERRCODE = '23514';
                 END IF;

                 IF NEW.status = 'approved'
                    AND (NEW.reviewed_by_employee_id IS NULL
                     OR NEW.reviewed_location_id IS NULL
                     OR NEW.reviewed_at IS NULL
                     OR NEW.rejection_reason IS NOT NULL) THEN
                     RAISE EXCEPTION 'approved payment attempts require a complete review record'
                         USING ERRCODE = '23514';
                 END IF;

                 IF NEW.status = 'rejected'
                    AND (NEW.reviewed_by_employee_id IS NULL
                     OR NEW.reviewed_location_id IS NULL
                     OR NEW.reviewed_at IS NULL
                     OR NEW.rejection_reason IS NULL
                     OR btrim(NEW.rejection_reason) = '') THEN
                     RAISE EXCEPTION 'rejected payment attempts require a complete review record'
                         USING ERRCODE = '23514';
                 END IF;

                 RETURN NEW;
            END;
            $function$
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER payment_attempts_preserve_history_before_write
            BEFORE UPDATE OR DELETE ON public.payment_attempts
            FOR EACH ROW EXECUTE FUNCTION public.payment_attempts_preserve_history()
            SQL);

        foreach (['refunds', 'refund_events'] as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE ON TABLE public.{$table} TO shawarma_app"
            );
        }
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.refunds_id_seq TO shawarma_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.refund_events_id_seq TO shawarma_app');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS order_items_immutable_before_delete ON public.order_items');
        DB::statement('DROP TRIGGER IF EXISTS order_items_immutable_before_update ON public.order_items');
        DB::statement('DROP TRIGGER IF EXISTS orders_preserve_financial_snapshots_before_update ON public.orders');
        DB::statement('DROP TRIGGER IF EXISTS payments_preserve_history_before_write ON public.payments');
        DB::statement('DROP TRIGGER IF EXISTS payment_attempts_preserve_history_before_write ON public.payment_attempts');
        DB::statement('DROP TRIGGER IF EXISTS order_status_history_immutable_before_delete ON public.order_status_history');
        DB::statement('DROP TRIGGER IF EXISTS order_status_history_immutable_before_update ON public.order_status_history');
        DB::statement('DROP TRIGGER IF EXISTS orders_status_transition_before_update ON public.orders');
        DB::statement('DROP TRIGGER IF EXISTS refund_events_immutable_before_delete ON public.refund_events');
        DB::statement('DROP TRIGGER IF EXISTS refund_events_immutable_before_update ON public.refund_events');
        DB::statement('DROP TRIGGER IF EXISTS refunds_enforce_gcash_before_write ON public.refunds');
        Schema::dropIfExists('refund_events');
        Schema::dropIfExists('refunds');
        DB::statement('DROP FUNCTION IF EXISTS public.order_history_is_immutable()');
        DB::statement('DROP FUNCTION IF EXISTS public.orders_preserve_financial_snapshots()');
        DB::statement('DROP FUNCTION IF EXISTS public.payments_preserve_history()');
        DB::statement('DROP FUNCTION IF EXISTS public.payment_attempts_preserve_history()');
        DB::statement('DROP FUNCTION IF EXISTS public.order_status_transition_guard()');
        DB::statement('DROP FUNCTION IF EXISTS public.refund_events_are_immutable()');
        DB::statement('DROP FUNCTION IF EXISTS public.refunds_enforce_gcash_and_lifecycle()');
        DB::statement('ALTER TABLE public.payments DROP CONSTRAINT IF EXISTS payments_id_order_unique');
    }
};
