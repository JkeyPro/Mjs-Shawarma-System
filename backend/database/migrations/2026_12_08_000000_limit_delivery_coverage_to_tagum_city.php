<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('barangays', function (Blueprint $table): void {
            $table->string('city', 100)->default('Tagum City')->index();
        });

        $barangays = [
            ['name' => 'Apokon', 'code' => '1102319001'],
            ['name' => 'Bincungan', 'code' => '1102319003'],
            ['name' => 'Busaon', 'code' => '1102319004'],
            ['name' => 'Canocotan', 'code' => '1102319005'],
            ['name' => 'Cuambogan', 'code' => '1102319006'],
            ['name' => 'La Filipina', 'code' => '1102319007'],
            ['name' => 'Liboganon', 'code' => '1102319008'],
            ['name' => 'Madaum', 'code' => '1102319009'],
            ['name' => 'Magdum', 'code' => '1102319010'],
            ['name' => 'Mankilam', 'code' => '1102319011'],
            ['name' => 'New Balamban', 'code' => '1102319012'],
            ['name' => 'Nueva Fuerza', 'code' => '1102319013'],
            ['name' => 'Pagsabangan', 'code' => '1102319014'],
            ['name' => 'Pandapan', 'code' => '1102319015'],
            ['name' => 'Magugpo Poblacion', 'code' => '1102319016'],
            ['name' => 'San Agustin', 'code' => '1102319018'],
            ['name' => 'San Isidro', 'code' => '1102319019'],
            ['name' => 'San Miguel', 'code' => '1102319020'],
            ['name' => 'Visayan Village', 'code' => '1102319022'],
            ['name' => 'Magugpo East', 'code' => '1102319023'],
            ['name' => 'Magugpo North', 'code' => '1102319024'],
            ['name' => 'Magugpo South', 'code' => '1102319025'],
            ['name' => 'Magugpo West', 'code' => '1102319026'],
        ];

        $officialCodes = [];
        foreach ($barangays as $barangay) {
            $officialCodes[] = $barangay['code'];
            DB::table('barangays')->updateOrInsert(
                ['code' => $barangay['code']],
                [
                    'name' => $barangay['name'],
                    'city' => 'Tagum City',
                    'is_active' => true,
                    'updated_at' => now(),
                    'created_at' => now(),
                ],
            );
        }

        DB::table('barangays')
            ->whereNotIn('code', $officialCodes)
            ->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('barangays', function (Blueprint $table): void {
            $table->dropColumn('city');
        });
    }
};
