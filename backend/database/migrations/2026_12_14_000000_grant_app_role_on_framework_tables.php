<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Laravel's default sessions, cache and queue tables were created without
 * privileges for the shawarma_app role, so login failed with
 * "permission denied for table sessions" on any freshly migrated database.
 * The users table also lacked INSERT, which broke registration.
 */
return new class extends Migration
{
    private const TABLES = [
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'password_reset_tokens',
    ];

    private const SEQUENCES = [
        'jobs_id_seq',
        'failed_jobs_id_seq',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.{$table} TO shawarma_app"
            );
        }

        foreach (self::SEQUENCES as $sequence) {
            DB::statement("GRANT USAGE, SELECT ON SEQUENCE public.{$sequence} TO shawarma_app");
        }

        // Customer registration and staff creation insert into users, which
        // previously only had SELECT and UPDATE.
        DB::statement('GRANT INSERT ON TABLE public.users TO shawarma_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.users_id_seq TO shawarma_app');
    }

    public function down(): void
    {
        DB::statement('REVOKE INSERT ON TABLE public.users FROM shawarma_app');
        DB::statement('REVOKE USAGE, SELECT ON SEQUENCE public.users_id_seq FROM shawarma_app');

        foreach (self::TABLES as $table) {
            DB::statement(
                "REVOKE SELECT, INSERT, UPDATE, DELETE ON TABLE public.{$table} FROM shawarma_app"
            );
        }

        foreach (self::SEQUENCES as $sequence) {
            DB::statement("REVOKE USAGE, SELECT ON SEQUENCE public.{$sequence} FROM shawarma_app");
        }
    }
};
