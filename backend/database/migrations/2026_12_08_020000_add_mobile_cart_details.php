<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_carts', function (Blueprint $table): void {
            $table->string('name', 150)->nullable();
            $table->text('details')->nullable();
            $table->unique('name', 'mobile_carts_name_unique');
        });
    }

    public function down(): void
    {
        Schema::table('mobile_carts', function (Blueprint $table): void {
            $table->dropUnique('mobile_carts_name_unique');
            $table->dropColumn(['name', 'details']);
        });
    }
};
