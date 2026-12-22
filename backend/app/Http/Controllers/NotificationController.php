<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'notifications' => $this->visibleNotifications($request->user())
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(50),
        ]);
    }

    public function markRead(Request $request, int $notification): JsonResponse
    {
        $record = $this->visibleNotifications($request->user())
            ->whereKey($notification)
            ->firstOrFail();
        if ($record->read_at === null) {
            $record->read_at = now();
            $record->save();
        }

        return response()->json(['notification' => $record->fresh()]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $updated = $this->visibleNotifications($request->user())
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['updated_count' => $updated]);
    }

    private function visibleNotifications(User $user): Builder
    {
        $employee = $user->employee;
        if ($employee && $employee->terminated_at === null) {
            if ($employee->hasRole('manager')) {
                return Notification::query()
                    ->where('recipient_user_id', $user->id)
                    ->where('recipient_type', 'staff');
            }
            if ($employee->hasRole('cashier')) {
                return Notification::query()
                    ->where('recipient_user_id', $user->id)
                    ->where('recipient_type', 'staff')
                    ->whereIn(
                        'location_id',
                        $employee->activeLocationAssignments()->select('location_id'),
                    );
            }
        }

        abort_unless($user->customerProfile, 403, 'A customer or authorized employee account is required.');

        return Notification::query()
            ->where('recipient_user_id', $user->id)
            ->where('recipient_type', 'customer');
    }
}
