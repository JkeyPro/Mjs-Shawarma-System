<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_transactions', function (Blueprint $table): void {
            $table->uuid('movement_reference')->nullable();
        });

        DB::statement(
            'CREATE INDEX inventory_transactions_movement_reference_index
             ON public.inventory_transactions (movement_reference)
             WHERE movement_reference IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::statement(
            'DROP INDEX IF EXISTS public.inventory_transactions_movement_reference_index'
        );
        Schema::table('inventory_transactions', function (Blueprint $table): void {
            $table->dropColumn('movement_reference');
        });
    }
};
