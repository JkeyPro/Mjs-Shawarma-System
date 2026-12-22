<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE public.product_categories
             ADD CONSTRAINT product_categories_name_not_blank_check
             CHECK (btrim(name) <> '')"
        );

        Schema::table('products', function (Blueprint $table): void {
            $table->foreignId('category_id')->nullable();
            $table->string('image_path', 512)->nullable();
            $table->foreign('category_id')
                ->references('id')
                ->on('product_categories')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.product_categories TO shawarma_app'
        );
        DB::statement(
            'GRANT USAGE, SELECT ON SEQUENCE public.product_categories_id_seq TO shawarma_app'
        );
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropForeign(['category_id']);
            $table->dropColumn(['category_id', 'image_path']);
        });
        Schema::dropIfExists('product_categories');
    }
};
