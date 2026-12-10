<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CashierPreparationController extends Controller
{
    public function orders(Request $request): JsonResponse
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee !== null
                && $employee->terminated_at === null
                && ($employee->hasRole('cashier') || $employee->hasRole('manager')),
            403,
            'An active Cashier or Manager account is required.',
        );

        $locationIds = $employee->hasRole('manager')
            ? DB::table('locations')->where('status', 'active')->pluck('id')
            : $employee->activeLocationAssignments()->orderBy('location_id')->pluck('location_id');

        if ($locationIds->isEmpty()) {
            return response()->json(['orders' => []]);
        }

        $orders = DB::table('orders')
            ->join('locations', 'locations.id', '=', 'orders.assigned_location_id')
            ->leftJoin('mobile_carts', 'mobile_carts.id', '=', 'orders.assigned_mobile_cart_id')
            ->whereIn('orders.assigned_location_id', $locationIds)
            ->whereIn('orders.status', ['confirmed', 'preparing'])
            ->orderBy('orders.submitted_at')
            ->orderBy('orders.id')
            ->get([
                'orders.id',
                'orders.order_number',
                'orders.status',
                'orders.submitted_at',
                'orders.assigned_location_id',
                'locations.name as location_name',
                'orders.assigned_mobile_cart_id',
                'mobile_carts.asset_code as mobile_cart_code',
            ]);

        $items = DB::table('order_items')
            ->whereIn('order_id', $orders->pluck('id'))
            ->orderBy('order_id')
            ->orderBy('id')
            ->get(['order_id', 'quantity', 'product_name_snapshot'])
            ->groupBy('order_id');

        return response()->json([
            'orders' => $orders->map(fn ($order): array => [
                'id' => (int) $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'submitted_at' => $order->submitted_at,
                'location_name' => $order->location_name,
                'mobile_cart_code' => $order->mobile_cart_code,
                'items' => ($items->get($order->id) ?? collect())
                    ->map(fn ($item): array => [
                        'quantity' => (int) $item->quantity,
                        'product_name' => $item->product_name_snapshot,
                    ])->values(),
            ])->values(),
        ]);
    }
}
