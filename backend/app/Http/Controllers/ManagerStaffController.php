<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use App\Services\SessionRevocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManagerStaffController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->manager($request);
        $employees = Employee::query()
            ->with([
                'user:id,email',
                'roles:id,name',
                'locationAssignments.location:id,location_code,name,status',
                'locationAssignments.assignedBy:id,full_name',
                'locationAssignments.revokedBy:id,full_name',
                'roleHistory.previousRole:id,name',
                'roleHistory.newRole:id,name',
                'roleHistory.actor:id,full_name',
            ])
            ->orderBy('full_name')
            ->get();

        return response()->json(['employees' => $employees]);
    }

    public function store(Request $request): JsonResponse
    {
        $manager = $this->manager($request);
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
        if (is_string($request->input('employee_number'))) {
            $request->merge(['employee_number' => mb_strtoupper(trim($request->input('employee_number')))]);
        }

        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:150'],
            'employee_number' => [
                'required',
                'string',
                'max:64',
                'regex:/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/',
                'unique:employees,employee_number',
            ],
            'mobile_number' => ['nullable', 'string', 'max:32'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', 'string', Rule::in(['manager', 'cashier', 'kitchen_staff'])],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
            'permissions' => ['prohibited'],
        ]);

        $employeeId = DB::transaction(function () use ($data, $manager): int {
            $actor = $this->lockManager($manager);
            $role = Role::query()
                ->where('name', $data['role'])
                ->where('is_system_role', true)
                ->lockForUpdate()
                ->first();
            if (! $role) {
                throw ValidationException::withMessages([
                    'role' => 'The selected system role is not available.',
                ]);
            }

            $now = now();
            $user = User::query()->create([
                'name' => trim($data['full_name']),
                'email' => mb_strtolower(trim($data['email'])),
                'password' => $data['password'],
            ]);
            $employee = Employee::query()->create([
                'user_id' => $user->id,
                'employee_number' => $data['employee_number'],
                'full_name' => trim($data['full_name']),
                'mobile_number' => isset($data['mobile_number'])
                    ? trim($data['mobile_number'])
                    : null,
                'hired_at' => $now,
                'terminated_at' => null,
                'must_change_password' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('employee_roles')->insert([
                'employee_id' => $employee->id,
                'role_id' => $role->id,
            ]);
            DB::table('employee_role_history')->insert([
                'employee_id' => $employee->id,
                'previous_role_id' => null,
                'new_role_id' => $role->id,
                'actor_employee_id' => $actor->id,
                'occurred_at' => $now,
            ]);

            return (int) $employee->id;
        });

        return response()->json([
            'employee_id' => $employeeId,
            'must_change_password' => true,
        ], 201);
    }

    public function updateRole(
        Request $request,
        int $employeeId,
        SessionRevocationService $sessions,
    ): JsonResponse {
        $manager = $this->manager($request);
        $data = $request->validate([
            'role' => ['required', 'string', Rule::in(['manager', 'cashier', 'kitchen_staff'])],
            'permissions' => ['prohibited'],
        ]);

        $changed = DB::transaction(function () use ($data, $employeeId, $manager, $sessions): bool {
            [$actor, $employee] = $this->lockManagerAndEmployee($manager, $employeeId);
            if ($employee->terminated_at !== null) {
                throw ValidationException::withMessages([
                    'employee' => 'A terminated employee cannot be assigned a role.',
                ]);
            }
            $newRole = Role::query()
                ->where('name', $data['role'])
                ->where('is_system_role', true)
                ->lockForUpdate()
                ->first();
            if (! $newRole) {
                throw ValidationException::withMessages([
                    'role' => 'The selected system role is not available.',
                ]);
            }

            $oldRoles = DB::table('employee_roles')
                ->where('employee_id', $employeeId)
                ->orderBy('role_id')
                ->lockForUpdate()
                ->pluck('role_id');
            if ($oldRoles->count() === 1 && (int) $oldRoles->first() === (int) $newRole->id) {
                return false;
            }

            DB::table('employee_roles')->where('employee_id', $employeeId)->delete();
            DB::table('employee_roles')->insert([
                'employee_id' => $employeeId,
                'role_id' => $newRole->id,
            ]);
            $now = now();
            foreach ($oldRoles as $oldRoleId) {
                DB::table('employee_role_history')->insert([
                    'employee_id' => $employeeId,
                    'previous_role_id' => $oldRoleId,
                    'new_role_id' => $newRole->id,
                    'actor_employee_id' => $actor->id,
                    'occurred_at' => $now,
                ]);
            }
            if ($oldRoles->isEmpty()) {
                DB::table('employee_role_history')->insert([
                    'employee_id' => $employeeId,
                    'previous_role_id' => null,
                    'new_role_id' => $newRole->id,
                    'actor_employee_id' => $actor->id,
                    'occurred_at' => $now,
                ]);
            }
            $user = User::query()->whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
            $user->session_version = (int) $user->session_version + 1;
            $user->save();
            $sessions->revokeAllFor($user);

            return true;
        });

        return response()->json(['updated' => $changed]);
    }

    public function deactivate(
        Request $request,
        int $employeeId,
        SessionRevocationService $sessions,
    ): JsonResponse {
        $manager = $this->manager($request);
        DB::transaction(function () use ($employeeId, $manager, $sessions): void {
            [$actor, $employee] = $this->lockManagerAndEmployee($manager, $employeeId);
            if ($employee->terminated_at !== null) {
                throw ValidationException::withMessages([
                    'employee' => 'This employee account is already inactive.',
                ]);
            }
            $user = User::query()->whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
            $now = now();
            DB::table('employees')->where('id', $employeeId)->update([
                'terminated_at' => $now,
                'terminated_by_employee_id' => $actor->id,
                'updated_at' => $now,
            ]);
            DB::table('employee_location_assignments')
                ->where('employee_id', $employeeId)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => $now,
                    'revoked_by_employee_id' => $actor->id,
                ]);
            DB::table('employee_deactivation_history')->insert([
                'employee_id' => $employeeId,
                'actor_employee_id' => $actor->id,
                'occurred_at' => $now,
            ]);
            $user->session_version = (int) $user->session_version + 1;
            $user->save();
            $sessions->revokeAllFor($user);
        });

        return response()->json(['deactivated' => true]);
    }

    public function assignLocation(Request $request, int $employeeId): JsonResponse
    {
        $manager = $this->manager($request);
        $data = $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'],
        ]);

        $assignmentId = DB::transaction(function () use ($data, $employeeId, $manager): int {
            [$actor, $employee] = $this->lockManagerAndEmployee($manager, $employeeId);
            if ($employee->terminated_at !== null) {
                throw ValidationException::withMessages([
                    'employee' => 'A terminated employee cannot receive an active location assignment.',
                ]);
            }
            $location = Location::query()
                ->whereKey($data['location_id'])
                ->lockForUpdate()
                ->firstOrFail();
            if ($location->status !== 'active') {
                throw ValidationException::withMessages([
                    'location_id' => 'Employees can only be assigned to active locations.',
                ]);
            }
            if (DB::table('employee_location_assignments')
                ->where('employee_id', $employeeId)
                ->where('location_id', $location->id)
                ->whereNull('revoked_at')
                ->exists()) {
                throw ValidationException::withMessages([
                    'location_id' => 'This employee already has an active assignment to the location.',
                ]);
            }

            return (int) DB::table('employee_location_assignments')->insertGetId([
                'employee_id' => $employeeId,
                'location_id' => $location->id,
                'assigned_at' => now(),
                'revoked_at' => null,
                'assigned_by_employee_id' => $actor->id,
            ]);
        });

        return response()->json(['assignment_id' => $assignmentId], 201);
    }

    public function revokeLocation(
        Request $request,
        int $employeeId,
        int $locationId,
    ): JsonResponse {
        $manager = $this->manager($request);
        DB::transaction(function () use ($employeeId, $locationId, $manager): void {
            [$actor, $employee] = $this->lockManagerAndEmployee($manager, $employeeId);
            if ($employee->terminated_at !== null) {
                throw ValidationException::withMessages([
                    'employee' => 'A terminated employee cannot have location assignments changed.',
                ]);
            }
            $assignment = DB::table('employee_location_assignments')
                ->where('employee_id', $employeeId)
                ->where('location_id', $locationId)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->first();
            if (! $assignment) {
                throw ValidationException::withMessages([
                    'assignment' => 'No active employee assignment exists for this location.',
                ]);
            }

            DB::table('employee_location_assignments')
                ->where('id', $assignment->id)
                ->update([
                    'revoked_at' => now(),
                    'revoked_by_employee_id' => $actor->id,
                ]);
        });

        return response()->json(['updated' => true, 'revoked_by_employee_id' => $manager->id]);
    }

    private function manager(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee !== null
                && $employee->terminated_at === null
                && $employee->hasRole('manager'),
            403,
            'An active Manager account is required.',
        );

        return $employee;
    }

    private function lockManager(Employee $manager): Employee
    {
        $locked = Employee::query()->whereKey($manager->id)->lockForUpdate()->firstOrFail();
        abort_unless(
            $locked->terminated_at === null && $locked->hasRole('manager'),
            403,
            'An active Manager account is required.',
        );

        return $locked;
    }

    private function lockManagerAndEmployee(Employee $manager, int $employeeId): array
    {
        $ids = [(int) $manager->id, $employeeId];
        sort($ids, SORT_NUMERIC);
        $lockedIds = DB::table('employees')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id);
        if ($lockedIds->count() !== count(array_unique($ids))) {
            abort(404);
        }

        return [$this->lockManager($manager), Employee::query()->findOrFail($employeeId)];
    }
}
