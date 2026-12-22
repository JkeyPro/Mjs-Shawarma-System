<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $cashierId = DB::table('roles')->where('name', 'cashier')->value('id');
        $kitchenId = DB::table('roles')->where('name', 'kitchen_staff')->value('id');

        if (! $cashierId || ! $kitchenId) {
            return;
        }

        DB::transaction(function () use ($cashierId, $kitchenId): void {
            DB::table('employee_roles')
                ->where('role_id', $kitchenId)
                ->whereNotExists(function ($query) use ($cashierId): void {
                    $query->select(DB::raw(1))
                        ->from('employee_roles as existing_cashier')
                        ->whereColumn('existing_cashier.employee_id', 'employee_roles.employee_id')
                        ->where('existing_cashier.role_id', $cashierId);
                })
                ->update(['role_id' => $cashierId]);

            DB::table('employee_roles')->where('role_id', $kitchenId)->delete();
            DB::table('roles')->where('id', $kitchenId)->update([
                'name' => 'legacy_kitchen_staff',
                'is_system_role' => false,
                'updated_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        DB::statement(
            "UPDATE public.roles
             SET name = 'kitchen_staff', is_system_role = TRUE, updated_at = CURRENT_TIMESTAMP
             WHERE name = 'legacy_kitchen_staff'"
        );
    }
};
