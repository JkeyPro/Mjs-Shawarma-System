<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique();
            $table->text('method');
            $table->text('status');
            $table->decimal('original_amount', 12, 2);
            $table->decimal('remaining_refundable_amount', 12, 2)->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.payments
             ADD CONSTRAINT payments_method_check CHECK (method IN ('cod','gcash')),
             ADD CONSTRAINT payments_status_check CHECK (
                 status IN (
                     'unpaid','pending_verification','paid','rejected','cancelled',
                     'refunded','partially_refunded'
                 )
             ),
             ADD CONSTRAINT payments_amount_check
             CHECK (
                 original_amount >= 0
                 AND remaining_refundable_amount >= 0
                 AND remaining_refundable_amount <= original_amount
             )"
        );

        Schema::create('payment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_id');
            $table->foreignId('order_id');
            $table->text('method');
            $table->text('status');
            $table->decimal('submitted_amount', 12, 2);
            $table->string('gcash_reference', 128)->nullable();
            $table->text('evidence_metadata')->nullable();
            $table->foreignId('submitted_by_customer_profile_id')->nullable();
            $table->timestampTz('submitted_at')->useCurrent();
            $table->foreignId('reviewed_by_employee_id')->nullable();
            $table->foreignId('reviewed_location_id')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('payment_id')->references('id')->on('payments')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('submitted_by_customer_profile_id')->references('id')->on('customer_profiles')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('reviewed_by_employee_id')->references('id')->on('employees')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('reviewed_location_id')->references('id')->on('locations')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.payment_attempts
             ADD CONSTRAINT payment_attempts_method_check CHECK (method IN ('cod','gcash')),
             ADD CONSTRAINT payment_attempts_status_check CHECK (
                 status IN (
                     'unpaid','pending_verification','approved','paid','rejected','cancelled'
                 )
             ),
             ADD CONSTRAINT payment_attempts_amount_check CHECK (submitted_amount >= 0)"
        );

        DB::statement(
            'CREATE UNIQUE INDEX payment_attempts_gcash_reference_unique
             ON public.payment_attempts (btrim(upper(gcash_reference)))
             WHERE gcash_reference IS NOT NULL'
        );

        DB::statement(
            'CREATE INDEX payment_attempts_order_status_index
             ON public.payment_attempts (order_id, status)'
        );

        foreach (['payments', 'payment_attempts'] as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.{$table} TO shawarma_app"
            );
            DB::statement(
                "GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO shawarma_app"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_attempts');
        Schema::dropIfExists('payments');
    }
};
