<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique();
            $table->string('full_name', 150);
            $table->string('mobile_number', 32)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.customer_profiles
             ADD CONSTRAINT customer_profiles_full_name_not_blank_check
             CHECK (btrim(full_name) <> '')"
        );

        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique();
            $table->string('employee_number', 64)->unique();
            $table->string('full_name', 150);
            $table->string('mobile_number', 32)->nullable();
            $table->timestampTz('hired_at');
            $table->timestampTz('terminated_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            "ALTER TABLE public.employees
             ADD CONSTRAINT employees_employee_number_not_blank_check
             CHECK (btrim(employee_number) <> ''),
             ADD CONSTRAINT employees_full_name_not_blank_check
             CHECK (btrim(full_name) <> ''),
             ADD CONSTRAINT employees_termination_check
             CHECK (terminated_at IS NULL OR terminated_at >= hired_at)"
        );

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64)->unique();
            $table->boolean('is_system_role')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE public.roles
             ADD CONSTRAINT roles_name_not_blank_check
             CHECK (btrim(name) <> '')"
        );

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 128)->unique();
            $table->text('description')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement(
            "ALTER TABLE public.permissions
             ADD CONSTRAINT permissions_name_not_blank_check
             CHECK (btrim(name) <> '')"
        );

        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->foreignId('role_id');
            $table->foreignId('permission_id');
            $table->primary(['role_id', 'permission_id']);
            $table->foreign('role_id')
                ->references('id')
                ->on('roles')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('permission_id')
                ->references('id')
                ->on('permissions')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        Schema::create('employee_roles', function (Blueprint $table): void {
            $table->foreignId('employee_id');
            $table->foreignId('role_id');
            $table->primary(['employee_id', 'role_id']);
            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('role_id')
                ->references('id')
                ->on('roles')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        Schema::create('employee_location_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('location_id');
            $table->timestampTz('assigned_at')->useCurrent();
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignId('assigned_by_employee_id');
            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('location_id')
                ->references('id')
                ->on('locations')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('assigned_by_employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'ALTER TABLE public.employee_location_assignments
             ADD CONSTRAINT employee_location_assignments_revocation_check
             CHECK (revoked_at IS NULL OR revoked_at >= assigned_at)'
        );

        DB::statement(
            'CREATE UNIQUE INDEX employee_location_assignments_active_unique
             ON public.employee_location_assignments (employee_id, location_id)
             WHERE revoked_at IS NULL'
        );

        DB::statement(
            'CREATE INDEX employee_location_assignments_location_active_index
             ON public.employee_location_assignments (location_id)
             WHERE revoked_at IS NULL'
        );

        $now = now();
        DB::table('roles')->insert([
            ['name' => 'manager', 'is_system_role' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'cashier', 'is_system_role' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        foreach ([
            'customer_profiles',
            'employees',
            'roles',
            'permissions',
            'role_permissions',
            'employee_roles',
            'employee_location_assignments',
        ] as $table) {
            DB::statement(
                "GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.{$table} TO shawarma_app"
            );
        }

        foreach ([
            'customer_profiles',
            'employees',
            'roles',
            'permissions',
            'employee_location_assignments',
        ] as $table) {
            DB::statement(
                "GRANT USAGE, SELECT ON SEQUENCE public.{$table}_id_seq TO shawarma_app"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_location_assignments');
        Schema::dropIfExists('employee_roles');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('customer_profiles');
    }
};
