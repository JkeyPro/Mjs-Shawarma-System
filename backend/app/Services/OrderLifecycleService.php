<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderLifecycleService
{
    public function __construct(
        private readonly InventoryReservationService $reservations,
        private readonly NotificationService $notifications,
    ) {}

    public function updatePreparationStatus(int $orderId, Employee $employee, string $toStatus): array
    {
        if ($employee->terminated_at !== null
            || (! $employee->hasRole('cashier')
                && ! $employee->hasRole('manager'))) {
            abort(403, 'An active employee with preparation access is required.');
        }

        return DB::transaction(function () use ($orderId, $employee, $toStatus): array {
            $order = $this->lockOrder($orderId);
            $this->authorizeLocation($employee, (int) $order->assigned_location_id);
            $allowed = ($order->status === 'confirmed' && $toStatus === 'preparing')
                || ($order->status === 'preparing' && $toStatus === 'ready')
            || ($order->status === 'ready'
                && $toStatus === 'completed');
            if (! $allowed) {
                throw ValidationException::withMessages([
                    'status' => 'The requested order status transition is not permitted.',
                ]);
            }
            if ($toStatus === 'preparing') {
                $paymentMethod = DB::table('payments')
                    ->where('order_id', $orderId)
                    ->value('method');
                if ($paymentMethod === 'gcash' && $order->payment_status !== 'paid') {
                    throw ValidationException::withMessages([
                        'order' => 'GCash payment must be approved before preparation begins.',
                    ]);
                }
                $this->reservations->commitOrderReservations($orderId, (int) $employee->id);
            }

            if ($toStatus === 'completed') {
                // Completing an order means the cashier has handed it over and
                // collected/confirmed payment. Update the financial state before
                // changing the order status so the database completion guard is
                // satisfied for POS orders as well.
                DB::table('payments')
                    ->where('order_id', $orderId)
                    ->update([
                        'status' => 'paid',
                        'updated_at' => now(),
                    ]);
                DB::table('orders')
                    ->where('id', $orderId)
                    ->update([
                        'payment_status' => 'paid',
                        'updated_at' => now(),
                    ]);
                $order->payment_status = 'paid';
            }

            $this->changeStatus($order, $toStatus, $employee, 'Order preparation status updated');
            if ($toStatus === 'completed') {
                DB::table('orders')
                    ->where('id', $orderId)
                    ->update(['completed_at' => now(), 'updated_at' => now()]);
            }
            $this->notifications->notifyCustomer(
                $orderId,
                'order_'.$toStatus,
                match ($toStatus) {
                    'preparing' => 'Order is being prepared',
                    'ready' => 'Order is ready',
                    default => $order->order_channel === 'online'
                        ? 'Online order completed'
                        : 'POS order completed',
                },
                match ($toStatus) {
                    'preparing' => 'The location has started preparing your order.',
                    'ready' => $order->order_channel === 'pos'
                        ? 'Your order is ready for counter pickup.'
                        : 'Your order is ready for contractor pickup.',
                    default => $order->order_channel === 'online'
                        ? 'Your online order was handed over and completed.'
                        : 'Your POS order was handed over and completed.',
                },
            );
            $this->notifications->notifyStaffForOrder(
                $orderId,
                'order_'.$toStatus,
                'Order status updated',
                'The order status changed to '.str_replace('_', ' ', $toStatus).'.',
            );

            if ($toStatus === 'completed') {
                return ['order_status' => $toStatus, 'completed_at' => now()->toISOString()];
            }

            return ['order_status' => $toStatus];
        });
    }

    public function cancelByCustomer(int $orderId, User $user): array
    {
        $profile = $user->customerProfile;
        abort_unless($profile, 403, 'Customer profile is required.');

        return DB::transaction(function () use ($orderId, $user, $profile): array {
            $order = $this->lockOrder($orderId);
            if ((int) $order->customer_profile_id !== (int) $profile->id) {
                abort(403, 'You are not authorized to cancel this order.');
            }

            $payment = DB::table('payments')->where('order_id', $orderId)->first();
            if (! $payment
                || $order->order_channel !== 'online'
                || $payment->method !== 'gcash'
                || $order->status !== 'pending_payment'
                || ! in_array($order->payment_status, ['pending_verification', 'rejected'], true)) {
                throw ValidationException::withMessages([
                    'order' => 'Only your pending, unapproved GCash order can be cancelled.',
                ]);
            }

            $this->reservations->releaseOrderReservations(
                $orderId,
                'customer',
                (int) $profile->id,
                'Customer cancelled pending GCash order',
            );
            DB::table('payment_attempts')
                ->where('order_id', $orderId)
                ->whereIn('status', ['pending_verification', 'rejected'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(function (object $attempt): void {
                    DB::table('payment_attempts')
                        ->where('id', $attempt->id)
                        ->update([
                            'status' => 'cancelled',
                            'updated_at' => now(),
                        ]);
                });
            DB::table('payments')
                ->where('id', $payment->id)
                ->lockForUpdate()
                ->update([
                    'status' => 'cancelled',
                    'remaining_refundable_amount' => '0.00',
                    'updated_at' => now(),
                ]);
            DB::table('orders')
                ->where('id', $orderId)
                ->update([
                    'payment_status' => 'cancelled',
                    'cancelled_at' => now(),
                    'updated_at' => now(),
                ]);
            $this->changeStatus($order, 'cancelled', null, 'Customer cancelled pending GCash order', $user->id);
            $this->notifications->notifyCustomer(
                $orderId,
                'order_cancelled',
                'Order cancelled',
                'Your pending GCash order has been cancelled. Any GCash refund, if applicable, is handled separately.',
            );

            return ['order_status' => 'cancelled', 'payment_status' => 'cancelled'];
        });
    }

    public function cancelByManager(int $orderId, Employee $manager, string $reason): array
    {
        if ($manager->terminated_at !== null || ! $manager->hasRole('manager')) {
            abort(403, 'An active Manager account is required to cancel this order.');
        }

        return DB::transaction(function () use ($orderId, $manager, $reason): array {
            $order = $this->lockOrder($orderId);
            $this->authorizeLocation($manager, (int) $order->assigned_location_id);
            if ($order->order_channel === 'pos'
                && DB::table('payments')->where('order_id', $orderId)->value('method') === 'cash') {
                throw ValidationException::withMessages([
                    'order' => 'Paid POS cash orders must use the Manager cash-return void workflow.',
                ]);
            }
            $eligibleStatus = $order->status === 'confirmed'
                || $order->status === 'delivery_failed';
            if (! $eligibleStatus) {
                throw ValidationException::withMessages([
                    'order' => 'This order cannot be cancelled by a Manager in its current status.',
                ]);
            }
            if ($order->status === 'delivery_failed') {
                $failureCount = DB::table('delivery_attempts')
                    ->where('order_id', $orderId)
                    ->where('outcome', 'failed')
                    ->count();
                if ($failureCount < 1 || $failureCount > 2) {
                    throw ValidationException::withMessages([
                        'delivery_attempts' => 'A failed delivery must be recorded before cancellation.',
                    ]);
                }
            }

            $this->reservations->releaseOrderReservations(
                $orderId,
                'employee',
                (int) $manager->id,
                'Manager cancelled order: '.trim($reason),
            );
            DB::table('orders')
                ->where('id', $orderId)
                ->update([
                    'cancelled_at' => now(),
                    'updated_at' => now(),
                ]);
            $this->changeStatus($order, 'cancelled', $manager, trim($reason));
            $this->notifications->notifyCustomer(
                $orderId,
                'order_cancelled',
                'Order cancelled',
                'A Manager cancelled your order. Any GCash refund, if applicable, is handled separately.',
            );

            return ['order_status' => 'cancelled', 'payment_status' => $order->payment_status];
        });
    }

    public function cancelPosPendingGcash(int $orderId, Employee $employee, string $reason): array
    {
        return DB::transaction(function () use ($orderId, $employee, $reason): array {
            $order = $this->lockOrder($orderId);
            $this->authorizeLocation($employee, (int) $order->assigned_location_id);
            if (! $employee->hasRole('cashier') && ! $employee->hasRole('manager')) {
                abort(403, 'An authorized Cashier or Manager is required.');
            }

            $payment = DB::table('payments')
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();
            if ($order->order_channel !== 'pos'
                || $order->status !== 'pending_payment'
                || ! $payment
                || $payment->method !== 'gcash'
                || ! in_array($order->payment_status, ['pending_verification', 'rejected'], true)) {
                throw ValidationException::withMessages([
                    'order' => 'Only unapproved POS GCash orders can be cancelled by staff.',
                ]);
            }

            $this->reservations->releaseOrderReservations(
                $orderId,
                'employee',
                (int) $employee->id,
                'POS GCash payment cancelled: '.trim($reason),
            );
            DB::table('payment_attempts')
                ->where('order_id', $orderId)
                ->whereIn('status', ['pending_verification', 'rejected'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(function (object $attempt): void {
                    DB::table('payment_attempts')
                        ->where('id', $attempt->id)
                        ->update(['status' => 'cancelled', 'updated_at' => now()]);
                });
            DB::table('payments')
                ->where('id', $payment->id)
                ->update([
                    'status' => 'cancelled',
                    'remaining_refundable_amount' => '0.00',
                    'updated_at' => now(),
                ]);
            DB::table('orders')
                ->where('id', $orderId)
                ->update([
                    'payment_status' => 'cancelled',
                    'cancelled_at' => now(),
                    'updated_at' => now(),
                ]);
            $this->changeStatus($order, 'cancelled', $employee, trim($reason));
            $this->notifications->notifyCustomer(
                $orderId,
                'order_cancelled',
                'POS order cancelled',
                'The unapproved POS GCash order was cancelled.',
            );
            $this->notifications->notifyStaffForOrder(
                $orderId,
                'pos_order_cancelled',
                'POS order cancelled',
                'An unapproved POS GCash order was cancelled.',
            );

            return ['order_status' => 'cancelled', 'payment_status' => 'cancelled'];
        });
    }

    public function voidPosCashOrder(
        int $orderId,
        Employee $manager,
        string $amount,
        string $reason,
    ): array {
        if (! $manager->hasRole('manager')) {
            abort(403, 'Only a Manager may void a paid POS cash order.');
        }

        return DB::transaction(function () use ($orderId, $manager, $amount, $reason): array {
            $order = $this->lockOrder($orderId);
            $this->authorizeLocation($manager, (int) $order->assigned_location_id);
            $payment = DB::table('payments')
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();
            if ($order->order_channel !== 'pos'
                || $order->status !== 'confirmed'
                || ! $payment
                || $payment->method !== 'cash'
                || $payment->status !== 'paid') {
                throw ValidationException::withMessages([
                    'order' => 'Only a confirmed, paid POS cash order can be voided.',
                ]);
            }

            $returnCents = $this->moneyToCents($amount);
            $remainingCents = $this->moneyToCents((string) $payment->remaining_refundable_amount);
            if ($returnCents <= 0 || $returnCents > $remainingCents) {
                throw ValidationException::withMessages([
                    'cash_return_amount' => 'Cash returned must be positive and no greater than the remaining POS cash balance.',
                ]);
            }

            $this->reservations->releaseOrderReservations(
                $orderId,
                'employee',
                (int) $manager->id,
                'Manager voided POS cash order: '.trim($reason),
            );
            $this->changeStatus($order, 'cancelled', $manager, trim($reason));
            DB::table('orders')
                ->where('id', $orderId)
                ->update([
                    'cancelled_at' => now(),
                    'updated_at' => now(),
                ]);

            return $this->recordCashReturn(
                $order,
                $payment,
                $manager,
                $returnCents,
                $reason,
                true,
            );
        });
    }

    public function recordPosCashReturn(
        int $orderId,
        Employee $manager,
        string $amount,
        string $reason,
    ): array {
        if (! $manager->hasRole('manager')) {
            abort(403, 'Only a Manager may record a POS cash return.');
        }

        return DB::transaction(function () use ($orderId, $manager, $amount, $reason): array {
            $order = $this->lockOrder($orderId);
            $this->authorizeLocation($manager, (int) $order->assigned_location_id);
            $payment = DB::table('payments')
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();
            if ($order->order_channel !== 'pos'
                || $order->status !== 'cancelled'
                || ! $payment
                || $payment->method !== 'cash'
                || ! in_array($payment->status, ['paid', 'partially_refunded'], true)) {
                throw ValidationException::withMessages([
                    'order' => 'Only a cancelled POS cash order with an outstanding balance can receive a cash return.',
                ]);
            }

            $returnCents = $this->moneyToCents($amount);
            $remainingCents = $this->moneyToCents((string) $payment->remaining_refundable_amount);
            if ($returnCents <= 0 || $returnCents > $remainingCents) {
                throw ValidationException::withMessages([
                    'cash_return_amount' => 'Cash returned must be positive and no greater than the remaining POS cash balance.',
                ]);
            }

            return $this->recordCashReturn(
                $order,
                $payment,
                $manager,
                $returnCents,
                $reason,
                false,
            );
        });
    }

    public function expirePendingGcashOrders(int $limit = 100): int
    {
        $orderIds = DB::table('orders')
            ->where('status', 'pending_payment')
            ->whereNotNull('gcash_deadline_at')
            ->where('gcash_deadline_at', '<=', now())
            ->orderBy('gcash_deadline_at')
            ->limit($limit)
            ->pluck('id');

        $expiredCount = 0;
        foreach ($orderIds as $orderId) {
            $expired = DB::transaction(function () use ($orderId): bool {
                $order = $this->lockOrder((int) $orderId);
                $payment = DB::table('payments')->where('order_id', $order->id)->first();
                if ($order->status !== 'pending_payment'
                    || $order->gcash_deadline_at === null
                    || now()->lt($order->gcash_deadline_at)
                    || ! $payment
                    || $payment->method !== 'gcash'
                    || ! in_array($payment->status, ['pending_verification', 'rejected'], true)) {
                    return false;
                }

                $this->reservations->releaseOrderReservations(
                    (int) $order->id,
                    'system',
                    (int) $order->id,
                    'GCash payment deadline expired',
                );
                DB::table('payment_attempts')
                    ->where('order_id', $order->id)
                    ->whereIn('status', ['pending_verification', 'rejected'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->each(function (object $attempt): void {
                        DB::table('payment_attempts')
                            ->where('id', $attempt->id)
                            ->update([
                                'status' => 'cancelled',
                                'updated_at' => now(),
                            ]);
                    });
                DB::table('payments')
                    ->where('id', $payment->id)
                    ->lockForUpdate()
                    ->update([
                        'status' => 'cancelled',
                        'remaining_refundable_amount' => '0.00',
                        'updated_at' => now(),
                    ]);
                DB::table('orders')
                    ->where('id', $order->id)
                    ->update([
                        'status' => 'expired',
                        'payment_status' => 'cancelled',
                        'expired_at' => now(),
                        'updated_at' => now(),
                    ]);
                $this->insertStatusHistory(
                    (int) $order->id,
                    'pending_payment',
                    'expired',
                    null,
                    null,
                    'GCash payment deadline expired',
                );
                $this->notifications->notifyCustomer(
                    (int) $order->id,
                    'order_expired',
                    'Payment deadline expired',
                    'Your GCash payment deadline has passed and the order has expired.',
                );

                return true;
            });

            $expiredCount += $expired ? 1 : 0;
        }

        return $expiredCount;
    }

    public function configureGcashDeadline(int $minutes): void
    {
        DB::transaction(function () use ($minutes): void {
            $setting = DB::table('app_settings')
                ->where('key', 'gcash_payment_deadline_minutes')
                ->lockForUpdate()
                ->first();
            if ($setting) {
                DB::table('app_settings')
                    ->where('id', $setting->id)
                    ->update(['value' => (string) $minutes, 'updated_at' => now()]);

                return;
            }

            DB::table('app_settings')->insert([
                'key' => 'gcash_payment_deadline_minutes',
                'value' => (string) $minutes,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function lockOrder(int $orderId): object
    {
        $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
        if (! $order) {
            abort(404);
        }

        return $order;
    }

    private function authorizeLocation(Employee $employee, int $locationId): void
    {
        if ($employee->terminated_at !== null) {
            abort(403, 'A terminated employee account cannot access order operations.');
        }
        if ($employee->hasRole('manager')) {
            return;
        }
        if ($employee->hasRole('cashier') && $employee->isAssignedToLocation($locationId)) {
            return;
        }
        abort(403, 'You are not authorized for this order location.');
    }

    private function changeStatus(
        object $order,
        string $toStatus,
        ?Employee $employee,
        string $reason,
        ?int $actorUserId = null,
    ): void {
        DB::table('orders')
            ->where('id', $order->id)
            ->update([
                'status' => $toStatus,
                'updated_at' => now(),
            ]);
        $this->insertStatusHistory(
            (int) $order->id,
            $order->status,
            $toStatus,
            $actorUserId ?? $employee?->user_id,
            $employee?->id,
            $reason,
        );
    }

    private function insertStatusHistory(
        int $orderId,
        string $fromStatus,
        string $toStatus,
        ?int $actorUserId,
        ?int $actorEmployeeId,
        string $reason,
    ): void {
        DB::table('order_status_history')->insert([
            'order_id' => $orderId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_user_id' => $actorUserId,
            'actor_employee_id' => $actorEmployeeId,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
    }

    private function recordCashReturn(
        object $order,
        object $payment,
        Employee $manager,
        int $amountCents,
        string $reason,
        bool $orderWasVoided,
    ): array {
        $remainingCents = $this->moneyToCents((string) $payment->remaining_refundable_amount)
            - $amountCents;
        $paymentStatus = $remainingCents === 0 ? 'refunded' : 'partially_refunded';
        $returnedAt = now();

        DB::table('pos_cash_returns')->insert([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'amount' => $this->centsToMoney($amountCents),
            'reason' => trim($reason),
            'returned_by_employee_id' => $manager->id,
            'returned_at' => $returnedAt,
            'created_at' => $returnedAt,
        ]);
        DB::table('payments')
            ->where('id', $payment->id)
            ->update([
                'status' => $paymentStatus,
                'remaining_refundable_amount' => $this->centsToMoney($remainingCents),
                'updated_at' => $returnedAt,
            ]);
        DB::table('orders')
            ->where('id', $order->id)
            ->update([
                'payment_status' => $paymentStatus,
                'updated_at' => $returnedAt,
            ]);
        $this->notifications->notifyCustomer(
            (int) $order->id,
            'pos_cash_returned',
            'POS cash returned',
            'A Manager recorded PHP '.$this->centsToMoney($amountCents).' returned for your POS order.',
        );

        return [
            'order_status' => $orderWasVoided ? 'cancelled' : $order->status,
            'payment_status' => $paymentStatus,
            'cash_returned' => $this->centsToMoney($amountCents),
            'remaining_cash_returnable' => $this->centsToMoney($remainingCents),
            'returned_at' => $returnedAt->toISOString(),
        ];
    }

    private function moneyToCents(string $amount): int
    {
        $amount = trim($amount);
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw ValidationException::withMessages([
                'cash_return_amount' => 'Cash returned must be a valid amount with at most two decimal places.',
            ]);
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function centsToMoney(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
