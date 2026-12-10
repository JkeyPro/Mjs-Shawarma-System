<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('payments')
            ->whereIn('order_id', DB::table('orders')
                ->where('status', 'completed')
                ->whereIn('payment_status', ['unpaid', 'pending_verification'])
                ->pluck('id'))
            ->update([
                'status' => 'paid',
                'updated_at' => now(),
            ]);

        DB::table('orders')
            ->where('status', 'completed')
            ->whereIn('payment_status', ['unpaid', 'pending_verification'])
            ->update([
                'payment_status' => 'paid',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Completed payment records are intentionally not reverted because the
        // original payment state is not safe to infer after reconciliation.
    }
};
