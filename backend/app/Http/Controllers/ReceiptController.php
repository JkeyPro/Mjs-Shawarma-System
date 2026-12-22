<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Order;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReceiptController extends Controller
{
    public function download(Request $request, Order $order): Response
    {
        $user = $request->user();
        $this->authorizeReceipt($user, $order);

        abort_unless(
            $order->status === 'completed',
            404,
            'Receipts are available only for completed orders.',
        );
        $payment = DB::table('payments')
            ->where('order_id', $order->id)
            ->where('status', 'paid')
            ->first();
        abort_unless($payment, 404, 'A paid order is required for a receipt.');

        $items = DB::table('order_items')
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();
        $promotions = DB::table('order_promotions')
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();
        $paymentAttempts = DB::table('payment_attempts')
            ->where('payment_id', $payment->id)
            ->orderBy('submitted_at')
            ->get([
                'method',
                'status',
                'submitted_amount',
                'gcash_reference',
                'submitted_at',
                'reviewed_at',
                'rejection_reason',
            ]);
        $paymentAttempts->transform(function (object $attempt): object {
            $attempt->submitted_at = Carbon::parse($attempt->submitted_at)
                ->setTimezone('Asia/Manila')
                ->format('Y-m-d H:i:s');
            $attempt->reviewed_at = $attempt->reviewed_at === null
                ? null
                : Carbon::parse($attempt->reviewed_at)
                    ->setTimezone('Asia/Manila')
                    ->format('Y-m-d H:i:s');

            return $attempt;
        });

        return Pdf::loadView('receipts.order', [
            'order' => $order,
            'items' => $items,
            'payment' => $payment,
            'paymentAttempts' => $paymentAttempts,
            'promotions' => $promotions,
            'logoBase64' => base64_encode((string) file_get_contents(public_path('images/mj-logo.png'))),
        ])->setPaper('a4')->download('receipt-'.$order->order_number.'.pdf');
    }

    private function authorizeReceipt(User $user, Order $order): void
    {
        $customerProfile = $user->customerProfile;
        if ($customerProfile && (int) $customerProfile->id === (int) $order->customer_profile_id) {
            return;
        }

        $employee = $user->employee;
        abort_unless(
            $employee instanceof Employee && $employee->terminated_at === null,
            403,
        );
        if ($employee->hasRole('manager')) {
            return;
        }
        abort_unless(
            $employee->hasRole('cashier')
                && $employee->isAssignedToLocation((int) $order->assigned_location_id),
            403,
        );
    }
}
