<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class NotificationService
{
    public function notifyCustomer(
        int $orderId,
        string $type,
        string $title,
        string $body,
    ): int {
        $order = DB::table('orders')
            ->where('id', $orderId)
            ->first(['order_channel', 'customer_profile_id']);
        if (! $order) {
            throw new RuntimeException('Cannot notify the customer because the order does not exist.');
        }

        if ($order->order_channel === 'pos' && $order->customer_profile_id === null) {
            return 0;
        }

        $customerUserId = DB::table('customer_profiles')
            ->where('id', $order->customer_profile_id)
            ->value('user_id');

        if ($customerUserId === null) {
            throw new RuntimeException('Cannot notify the customer because the order owner is missing.');
        }

        return (int) DB::table('notifications')->insertGetId([
            'recipient_user_id' => $customerUserId,
            'recipient_type' => 'customer',
            'location_id' => null,
            'order_id' => $orderId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'read_at' => null,
            'created_at' => now(),
        ]);
    }

    public function notifyStaffForOrder(
        int $orderId,
        string $type,
        string $title,
        string $body,
    ): int {
        $locationId = DB::table('orders')->where('id', $orderId)->value('assigned_location_id');
        if ($locationId === null) {
            throw new RuntimeException('Cannot notify staff because the order location is missing.');
        }

        $recipientIds = DB::table('employees')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->join('employee_roles', 'employee_roles.employee_id', '=', 'employees.id')
            ->join('roles', 'roles.id', '=', 'employee_roles.role_id')
            ->whereNull('employees.terminated_at')
            ->where(function ($query) use ($locationId): void {
                $query->where('roles.name', 'manager')
                    ->orWhere(function ($cashierQuery) use ($locationId): void {
                        $cashierQuery->where('roles.name', 'cashier')
                            ->whereExists(function ($assignmentQuery) use ($locationId): void {
                                $assignmentQuery->selectRaw('1')
                                    ->from('employee_location_assignments')
                                    ->whereColumn(
                                        'employee_location_assignments.employee_id',
                                        'employees.id',
                                    )
                                    ->where('employee_location_assignments.location_id', $locationId)
                                    ->whereNull('employee_location_assignments.revoked_at');
                            });
                    });
            })
            ->distinct()
            ->pluck('users.id');

        foreach ($recipientIds as $recipientUserId) {
            DB::table('notifications')->insert([
                'recipient_user_id' => $recipientUserId,
                'recipient_type' => 'staff',
                'location_id' => $locationId,
                'order_id' => $orderId,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'read_at' => null,
                'created_at' => now(),
            ]);
        }

        return $recipientIds->count();
    }
}
