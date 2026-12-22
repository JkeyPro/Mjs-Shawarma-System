<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'CREATE INDEX orders_report_submitted_index
             ON public.orders (submitted_at, status, order_channel)'
        );
        DB::statement(
            'CREATE INDEX orders_report_completed_index
             ON public.orders (completed_at)
             WHERE status = \'completed\''
        );
        DB::statement(
            'CREATE INDEX promotion_usages_report_used_index
             ON public.promotion_usages (used_at, promotion_id)'
        );
        DB::statement(
            'CREATE INDEX inventory_transactions_report_occurred_index
             ON public.inventory_transactions (occurred_at, id)'
        );
        DB::statement(
            'CREATE INDEX delivery_attempts_report_recorded_index
             ON public.delivery_attempts (recorded_at, id)
             WHERE outcome IS NOT NULL'
        );
        DB::statement(
            'CREATE INDEX refunds_report_requested_index
             ON public.refunds (requested_at, status)'
        );
        DB::statement(
            'CREATE INDEX refunds_report_refunded_index
             ON public.refunds (refunded_at, id)
             WHERE status = \'refunded\''
        );
    }

    public function down(): void
    {
        foreach ([
            'refunds_report_refunded_index',
            'refunds_report_requested_index',
            'delivery_attempts_report_recorded_index',
            'inventory_transactions_report_occurred_index',
            'promotion_usages_report_used_index',
            'orders_report_completed_index',
            'orders_report_submitted_index',
        ] as $index) {
            DB::statement("DROP INDEX IF EXISTS public.{$index}");
        }
    }
};
