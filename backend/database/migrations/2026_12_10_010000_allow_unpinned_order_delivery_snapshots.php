<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.order_delivery_address_snapshots ALTER COLUMN latitude DROP NOT NULL');
        DB::statement('ALTER TABLE public.order_delivery_address_snapshots ALTER COLUMN longitude DROP NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE public.order_delivery_address_snapshots ALTER COLUMN latitude SET NOT NULL');
        DB::statement('ALTER TABLE public.order_delivery_address_snapshots ALTER COLUMN longitude SET NOT NULL');
    }
};
