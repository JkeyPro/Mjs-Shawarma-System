<?php

namespace App\Http\Controllers;

use App\Models\CustomerProfile;
use App\Models\User;
use App\Services\SessionRevocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
{
    if (is_string($request->input('email'))) {
        $request->merge([
            'email' => mb_strtolower(trim($request->input('email')))
        ]);
    }

    $validated = $request->validate([
        'full_name' => ['required', 'string', 'max:150'],
        'mobile_number' => ['required', 'string', 'max:32'],
        'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        'password' => ['required', 'string', 'min:10', 'confirmed'],
    ]);

    $user = DB::transaction(function () use ($validated): User {
        $user = User::create([
            'name' => trim($validated['full_name']),
            'email' => mb_strtolower(trim($validated['email'])),
            'password' => $validated['password'],
        ]);

        CustomerProfile::create([
            'user_id' => $user->id,
            'full_name' => trim($validated['full_name']),
            'mobile_number' => trim($validated['mobile_number']),
        ]);

        return $user;
    });

    Auth::guard('web')->login($user);
    $request->session()->regenerate();
    $this->startAccountSession($request, $user);

    return response()->json([
        'user' => $this->userPayload($user)
    ], 201);
}

    public function login(Request $request): JsonResponse
    {

        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (!Auth::attempt($credentials)) {
            return response()->json(['message' => 'The provided credentials are incorrect.'], 422);
        }

        $request->session()->regenerate();

        return response()->json(['user' => $request->user()]);

        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $credentials = [
            'email' => mb_strtolower(trim($validated['email'])),
            'password' => $validated['password'],
        ];

        if (! Auth::guard('web')->attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => 'The supplied credentials are invalid.',
            ]);
        }

        $request->session()->regenerate();
        $user = $request->user();
        $employee = $user?->employee;
        if ($employee && $employee->terminated_at !== null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => 'The supplied credentials are invalid.',
            ]);
        }
        $this->startAccountSession($request, $user);

        return response()->json(['user' => $this->userPayload($user)]);

    }

    public function me(Request $request): JsonResponse
    {

        if (!$request->user()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return response()->json(['user' => $request->user()]);

        return response()->json(['user' => $this->userPayload($request->user())]);

    }

    public function logout(Request $request): JsonResponse
    {

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Logged out.']);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Auth::forgetGuards();

        return response()->json(['logged_out' => true]);
    }

    public function updatePassword(
        Request $request,
        SessionRevocationService $sessions,
    ): JsonResponse {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:10', 'confirmed', 'different:current_password'],
        ]);
        $user = $request->user();
        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'The current password is incorrect.',
            ]);
        }

        DB::transaction(function () use ($validated, $user, $sessions): void {
            $employee = DB::table('employees')
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! Hash::check($validated['current_password'], $lockedUser->password)) {
                throw ValidationException::withMessages([
                    'current_password' => 'The current password is incorrect.',
                ]);
            }
            $lockedUser->password = $validated['password'];
            $lockedUser->session_version = (int) $lockedUser->session_version + 1;
            $lockedUser->save();
            if ($employee) {
                DB::table('employees')
                    ->where('id', $employee->id)
                    ->update([
                        'must_change_password' => false,
                        'updated_at' => now(),
                    ]);
            }
            $sessions->revokeAllFor($lockedUser);
        });

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'password_changed' => true,
            'logged_out' => true,
        ]);
    }

    private function userPayload(User $user): array
    {
        $user->load([
            'customerProfile',
            'employee.roles',
            'employee.activeLocationAssignments',
        ]);
        $employee = $user->employee;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'customer_profile' => $user->customerProfile,
            'employee' => $employee ? [
                'id' => $employee->id,
                'full_name' => $employee->full_name,
                'must_change_password' => (bool) $employee->must_change_password,
                'roles' => $employee->roles->pluck('name')->values(),
                'location_ids' => $employee->activeLocationAssignments->pluck('location_id')->values(),
            ] : null,
        ];
    }

    private function startAccountSession(Request $request, User $user): void
    {
        $user->refresh();
        $request->session()->put([
            'account_session_version' => (int) $user->session_version,
            'account_session_activity_at' => now()->timestamp,
        ]);

    }
}
