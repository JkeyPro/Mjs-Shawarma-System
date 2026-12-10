<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.order_assignment_history DROP CONSTRAINT IF EXISTS order_assignment_history_method_check');
        DB::statement("ALTER TABLE public.order_assignment_history ADD CONSTRAINT order_assignment_history_method_check CHECK (assignment_method IN ('automatic','manager_override','customer_choice'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE public.order_assignment_history SET assignment_method = 'automatic' WHERE assignment_method = 'customer_choice'");
        DB::statement('ALTER TABLE public.order_assignment_history DROP CONSTRAINT IF EXISTS order_assignment_history_method_check');
        DB::statement("ALTER TABLE public.order_assignment_history ADD CONSTRAINT order_assignment_history_method_check CHECK (assignment_method IN ('automatic','manager_override'))");
    }
};
