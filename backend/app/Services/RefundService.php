<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundService
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function request(
        int $orderId,
        Employee $manager,
        string $amount,
        string $reason,
    ): array {
        $this->requireManager($manager);

        return DB::transaction(function () use ($orderId, $manager, $amount, $reason): array {
            $order = $this->lockOrder($orderId);
            $payment = DB::table('payments')
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();
            if (! $payment
                || $payment->method !== 'gcash'
                || ! in_array($payment->status, ['paid', 'partially_refunded'], true)) {
                throw ValidationException::withMessages([
                    'refund' => 'Only paid GCash orders can have a refund request.',
                ]);
            }

            $amountCents = $this->moneyToCents($amount);
            $remainingCents = $this->moneyToCents((string) $payment->remaining_refundable_amount);
            if ($amountCents <= 0 || $amountCents > $remainingCents) {
                throw ValidationException::withMessages([
                    'amount' => 'The refund must be positive and cannot exceed the remaining refundable amount.',
                ]);
            }

            $refundId = DB::table('refunds')->insertGetId([
                'payment_id' => $payment->id,
                'order_id' => $orderId,
                'status' => 'requested',
                'amount' => $this->centsToMoney($amountCents),
                'reason' => trim($reason),
                'requested_by_employee_id' => $manager->id,
                'requested_at' => now(),
                'reviewed_by_employee_id' => null,
                'reviewed_at' => null,
                'processing_started_at' => null,
                'refunded_at' => null,
                'actual_gcash_refund_reference' => null,
                'completion_evidence_metadata' => null,
                'completed_by_employee_id' => null,
                'failed_at' => null,
                'failure_reason' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->recordEvent($refundId, null, 'requested', $manager, $reason);
            $this->notifications->notifyCustomer(
                $orderId,
                'refund_requested',
                'GCash refund requested',
                'A Manager recorded a GCash refund request for your order.',
            );

            return ['refund_id' => $refundId, 'status' => 'requested'];
        });
    }

    public function approve(int $refundId, Employee $manager): array
    {
        $this->requireManager($manager);

        return DB::transaction(function () use ($refundId, $manager): array {
            [$order, $payment, $refund] = $this->lockRefundContext($refundId);
            if ($refund->status !== 'requested') {
                throw ValidationException::withMessages([
                    'refund' => 'Only requested refunds may be approved.',
                ]);
            }

            $remainingCents = $this->moneyToCents((string) $payment->remaining_refundable_amount);
            $reservedTotal = DB::table('refunds')
                ->where('payment_id', $payment->id)
                ->whereIn('status', ['approved', 'processing'])
                ->where('id', '<>', $refundId)
                ->selectRaw('COALESCE(SUM(amount), 0)::text AS total_amount')
                ->value('total_amount');
            $reservedCents = $this->moneyToCents((string) $reservedTotal);
            $amountCents = $this->moneyToCents((string) $refund->amount);
            if ($amountCents + $reservedCents > $remainingCents) {
                throw ValidationException::withMessages([
                    'refund' => 'Approving this refund would exceed the remaining refundable payment.',
                ]);
            }

            $this->transition($refund, 'approved', $manager, null, [
                'reviewed_by_employee_id' => $manager->id,
                'reviewed_at' => now(),
            ]);
            $this->notifyCustomerRefund(
                (int) $order->id,
                'refund_approved',
                'GCash refund approved',
                'A Manager approved the GCash refund request. The refund is not complete until funds are sent.',
            );

            return ['refund_id' => $refundId, 'status' => 'approved'];
        });
    }

    public function reject(int $refundId, Employee $manager, string $reason): array
    {
        $this->requireManager($manager);

        return DB::transaction(function () use ($refundId, $manager, $reason): array {
            [$order, , $refund] = $this->lockRefundContext($refundId);
            if ($refund->status !== 'requested') {
                throw ValidationException::withMessages([
                    'refund' => 'Only requested refunds may be rejected.',
                ]);
            }
            $this->transition($refund, 'rejected', $manager, trim($reason), [
                'reviewed_by_employee_id' => $manager->id,
                'reviewed_at' => now(),
            ]);
            $this->notifyCustomerRefund(
                (int) $order->id,
                'refund_rejected',
                'GCash refund request rejected',
                'A Manager rejected the GCash refund request.',
            );

            return ['refund_id' => $refund->id, 'status' => 'rejected'];
        });
    }

    public function startProcessing(int $refundId, Employee $manager): array
    {
        $this->requireManager($manager);

        return DB::transaction(function () use ($refundId, $manager): array {
            [$order, , $refund] = $this->lockRefundContext($refundId);
            if ($refund->status !== 'approved') {
                throw ValidationException::withMessages([
                    'refund' => 'Only approved refunds may enter processing.',
                ]);
            }
            $this->transition($refund, 'processing', $manager, null, [
                'processing_started_at' => now(),
            ]);
            $this->notifyCustomerRefund(
                (int) $order->id,
                'refund_processing',
                'GCash refund processing',
                'The approved GCash refund is being processed.',
            );

            return ['refund_id' => $refund->id, 'status' => 'processing'];
        });
    }

    public function complete(
        int $refundId,
        Employee $manager,
        string $actualReference,
        string $evidenceMetadata,
    ): array {
        $this->requireManager($manager);

        return DB::transaction(function () use (
            $refundId,
            $manager,
            $actualReference,
            $evidenceMetadata,
        ): array {
            [, $payment, $refund] = $this->lockRefundContext($refundId);
            if ($refund->status !== 'processing') {
                throw ValidationException::withMessages([
                    'refund' => 'Only processing refunds can be recorded as completed.',
                ]);
            }

            $remainingCents = $this->moneyToCents((string) $payment->remaining_refundable_amount);
            $amountCents = $this->moneyToCents((string) $refund->amount);
            if ($amountCents > $remainingCents) {
                throw ValidationException::withMessages([
                    'refund' => 'The refund exceeds the remaining refundable balance.',
                ]);
            }
            $newRemainingCents = $remainingCents - $amountCents;
            $now = now();
            $this->transition($refund, 'refunded', $manager, null, [
                'refunded_at' => $now,
                'actual_gcash_refund_reference' => trim($actualReference),
                'completion_evidence_metadata' => trim($evidenceMetadata),
                'completed_by_employee_id' => $manager->id,
            ]);

            DB::table('payments')
                ->where('id', $payment->id)
                ->update([
                    'remaining_refundable_amount' => $this->centsToMoney($newRemainingCents),
                    'status' => $newRemainingCents === 0 ? 'refunded' : 'partially_refunded',
                    'updated_at' => $now,
                ]);
            DB::table('orders')
                ->where('id', $refund->order_id)
                ->update([
                    'payment_status' => $newRemainingCents === 0 ? 'refunded' : 'partially_refunded',
                    'updated_at' => $now,
                ]);
            $this->notifyCustomerRefund(
                (int) $refund->order_id,
                'refund_completed',
                'GCash refund completed',
                'The GCash refund was recorded as sent.',
            );

            return [
                'refund_id' => $refundId,
                'status' => 'refunded',
                'remaining_refundable_amount' => $this->centsToMoney($newRemainingCents),
            ];
        });
    }

    public function fail(int $refundId, Employee $manager, string $reason): array
    {
        $this->requireManager($manager);

        return DB::transaction(function () use ($refundId, $manager, $reason): array {
            [$order, , $refund] = $this->lockRefundContext($refundId);
            if ($refund->status !== 'processing') {
                throw ValidationException::withMessages([
                    'refund' => 'Only processing refunds can be marked failed.',
                ]);
            }
            $this->transition($refund, 'failed', $manager, trim($reason), [
                'failed_at' => now(),
                'failure_reason' => trim($reason),
            ]);
            $this->notifyCustomerRefund(
                (int) $order->id,
                'refund_failed',
                'GCash refund failed',
                'The GCash refund could not be completed. A Manager will review the recorded outcome.',
            );

            return ['refund_id' => $refund->id, 'status' => 'failed'];
        });
    }

    private function lockRefundContext(int $refundId): array
    {
        $reference = DB::table('refunds')->where('id', $refundId)->first();
        if (! $reference) {
            abort(404);
        }
        $order = $this->lockOrder((int) $reference->order_id);
        $payment = DB::table('payments')
            ->where('id', $reference->payment_id)
            ->lockForUpdate()
            ->first();
        $refund = DB::table('refunds')
            ->where('id', $refundId)
            ->lockForUpdate()
            ->first();
        if (! $payment || ! $refund) {
            abort(404);
        }

        return [$order, $payment, $refund];
    }

    private function transition(
        object $refund,
        string $status,
        Employee $manager,
        ?string $reason,
        array $attributes = [],
    ): void {
        DB::table('refunds')
            ->where('id', $refund->id)
            ->update([
                ...$attributes,
                'status' => $status,
                'updated_at' => now(),
            ]);
        $this->recordEvent((int) $refund->id, $refund->status, $status, $manager, $reason);
    }

    private function recordEvent(
        int $refundId,
        ?string $fromStatus,
        string $toStatus,
        Employee $manager,
        ?string $reason,
    ): void {
        DB::table('refund_events')->insert([
            'refund_id' => $refundId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_employee_id' => $manager->id,
            'reason' => $reason,
            'event_metadata' => null,
            'occurred_at' => now(),
        ]);
    }

    private function notifyCustomerRefund(
        int $orderId,
        string $type,
        string $title,
        string $body,
    ): void {
        $this->notifications->notifyCustomer($orderId, $type, $title, $body);
    }

    private function lockOrder(int $orderId): object
    {
        $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
        if (! $order) {
            abort(404);
        }

        return $order;
    }

    private function requireManager(Employee $employee): void
    {
        abort_unless(
            $employee->terminated_at === null && $employee->hasRole('manager'),
            403,
            'An active Manager account is required to manage GCash refunds.',
        );
    }

    private function moneyToCents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function centsToMoney(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
