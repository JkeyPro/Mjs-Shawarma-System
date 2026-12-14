<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('session_version')->default(1);
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->boolean('must_change_password')->default(false);
            $table->foreignId('terminated_by_employee_id')->nullable();
            $table->foreign('terminated_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "INSERT INTO public.roles (name, is_system_role, created_at, updated_at)
             VALUES ('kitchen_staff', TRUE, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );

        Schema::table('employee_location_assignments', function (Blueprint $table): void {
            $table->foreignId('revoked_by_employee_id')->nullable();
            $table->foreign('revoked_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        Schema::create('employee_role_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('previous_role_id')->nullable();
            $table->foreignId('new_role_id');
            $table->foreignId('actor_employee_id');
            $table->timestampTz('occurred_at')->useCurrent();
            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('previous_role_id')
                ->references('id')
                ->on('roles')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('new_role_id')
                ->references('id')
                ->on('roles')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('actor_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        Schema::create('employee_deactivation_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('actor_employee_id');
            $table->timestampTz('occurred_at')->useCurrent();
            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('actor_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::unprepared(
            'CREATE OR REPLACE FUNCTION public.prevent_employee_history_mutation()
             RETURNS trigger
             LANGUAGE plpgsql
             AS $function$
             BEGIN
                 RAISE EXCEPTION \'employee history is immutable\';
             END;
             $function$'
        );
        foreach (['employee_role_history', 'employee_deactivation_history'] as $table) {
            DB::statement(
                "CREATE TRIGGER {$table}_immutable_before_update
                 BEFORE UPDATE ON public.{$table}
                 FOR EACH ROW
                 EXECUTE FUNCTION public.prevent_employee_history_mutation()"
            );
            DB::statement(
                "CREATE TRIGGER {$table}_immutable_before_delete
                 BEFORE DELETE ON public.{$table}
                 FOR EACH ROW
                 EXECUTE FUNCTION public.prevent_employee_history_mutation()"
            );
        }

        DB::statement(
            'ALTER TABLE public.users
             ADD CONSTRAINT users_session_version_positive_check CHECK (session_version > 0)'
        );
        DB::statement(
            'ALTER TABLE public.employee_role_history
             ADD CONSTRAINT employee_role_history_change_check
             CHECK (previous_role_id IS NULL OR previous_role_id <> new_role_id)'
        );
        DB::statement(
            'CREATE INDEX employee_role_history_employee_time_index
             ON public.employee_role_history (employee_id, occurred_at DESC)'
        );
        DB::statement(
            'CREATE INDEX employee_deactivation_history_employee_time_index
             ON public.employee_deactivation_history (employee_id, occurred_at DESC)'
        );

        DB::statement(
            'GRANT SELECT, UPDATE ON TABLE public.users TO shawarma_app'
        );
        DB::statement(
            'GRANT SELECT, INSERT ON TABLE public.employee_role_history TO shawarma_app'
        );
        DB::statement(
            'GRANT SELECT, INSERT ON TABLE public.employee_deactivation_history TO shawarma_app'
        );
        foreach (['employee_role_history', 'employee_deactivation_history'] as $table) {
            DB::statement(
                "GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO shawarma_app"
            );
        }
    }

    public function down(): void
    {
        foreach (['employee_role_history', 'employee_deactivation_history'] as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_before_delete ON public.{$table}");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_before_update ON public.{$table}");
        }
        DB::statement('DROP FUNCTION IF EXISTS public.prevent_employee_history_mutation()');
        Schema::dropIfExists('employee_deactivation_history');
        Schema::dropIfExists('employee_role_history');
        Schema::table('employee_location_assignments', function (Blueprint $table): void {
            $table->dropForeign(['revoked_by_employee_id']);
            $table->dropColumn('revoked_by_employee_id');
        });
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropForeign(['terminated_by_employee_id']);
            $table->dropColumn(['terminated_by_employee_id', 'must_change_password']);
        });
        DB::statement(
            'ALTER TABLE public.users
             DROP CONSTRAINT IF EXISTS users_session_version_positive_check'
        );
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('session_version');
        });
        DB::table('roles')->where('name', 'kitchen_staff')->delete();
    }
};
