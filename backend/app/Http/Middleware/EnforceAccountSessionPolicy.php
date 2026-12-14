<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnforceAccountSessionPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }
        $user->refresh();
        $testingWithoutSession = app()->environment('testing') && ! $request->hasSession();
        if (! $request->hasSession() && ! $testingWithoutSession) {
            return response()->json(['message' => 'An authenticated browser session is required.'], 401);
        }

        $session = $testingWithoutSession ? null : $request->session();
        $employee = $user->employee;
        if ($employee?->terminated_at !== null) {
            return $this->invalidate($request, 'This employee account is inactive. Please sign in again.');
        }

        $sessionVersion = $session?->get('account_session_version');
        if ($sessionVersion !== null && (int) $sessionVersion !== (int) $user->session_version) {
            return $this->invalidate($request, 'Your session has expired. Please sign in again.');
        }

        $now = now()->timestamp;
        $lastActivity = $session?->get('account_session_activity_at');
        $timeout = (int) config(
            $employee ? 'session.employee_idle_timeout' : 'session.customer_idle_timeout',
        );
        if ($lastActivity !== null) {
            $elapsed = $now - (int) $lastActivity;
            if ($elapsed < 0 || $elapsed >= $timeout) {
                return $this->invalidate($request, 'Your session has expired. Please sign in again.');
            }
        }

        $session?->put('account_session_version', (int) $user->session_version);
        $session?->put('account_session_activity_at', $now);

        if ($employee?->must_change_password
            && ! $request->routeIs('auth.me', 'auth.logout', 'account.password')) {
            return response()->json([
                'message' => 'Change your temporary password before using this account.',
                'code' => 'password_change_required',
            ], 423);
        }

        return $next($request);
    }

    private function invalidate(Request $request, string $message): JsonResponse
    {
        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => $message], 401);
    }
}
