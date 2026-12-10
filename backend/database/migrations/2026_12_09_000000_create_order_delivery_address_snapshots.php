<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_delivery_address_snapshots', function (Blueprint $table): void {
            $table->foreignId('order_id')->primary()->constrained('orders')->restrictOnDelete()->restrictOnUpdate();
            $table->string('recipient_name', 150);
            $table->string('contact_number', 32);
            $table->text('full_address');
            $table->string('barangay_name', 150);
            $table->string('city', 100);
            $table->string('province', 100);
            $table->text('landmark')->nullable();
            $table->text('delivery_instructions')->nullable();
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->timestampTz('captured_at');
            $table->timestampTz('created_at')->useCurrent();
        });

        $legacySnapshots = DB::table('orders')
            ->join('customer_addresses', 'customer_addresses.id', '=', 'orders.customer_address_id')
            ->join('customer_profiles', 'customer_profiles.id', '=', 'orders.customer_profile_id')
            ->join('barangays', 'barangays.id', '=', 'customer_addresses.barangay_id')
            ->whereNotNull('orders.customer_address_id')
            ->select([
                'orders.id as order_id',
                'customer_profiles.full_name as recipient_name',
                'customer_addresses.recipient_mobile_number as contact_number',
                'customer_addresses.full_address',
                'barangays.name as barangay_name',
                'barangays.city',
                DB::raw("'Davao del Norte' as province"),
                'customer_addresses.landmark',
                'customer_addresses.delivery_instructions',
                'customer_addresses.latitude',
                'customer_addresses.longitude',
                'orders.submitted_at as captured_at',
                'orders.submitted_at as created_at',
            ]);

        DB::table('order_delivery_address_snapshots')->insertUsing([
            'order_id',
            'recipient_name',
            'contact_number',
            'full_address',
            'barangay_name',
            'city',
            'province',
            'landmark',
            'delivery_instructions',
            'latitude',
            'longitude',
            'captured_at',
            'created_at',
        ], $legacySnapshots);

        DB::statement('GRANT SELECT, INSERT ON TABLE public.order_delivery_address_snapshots TO shawarma_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('order_delivery_address_snapshots');
    }
};
