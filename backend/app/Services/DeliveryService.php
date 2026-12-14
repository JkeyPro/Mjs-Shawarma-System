<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryService
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function assignContractor(int $orderId, Employee $employee, array $contractor): array
    {
        return DB::transaction(function () use ($orderId, $employee, $contractor): array {
            $order = $this->lockOrder($orderId);
            if ($order->order_channel !== 'online') {
                throw ValidationException::withMessages([
                    'order' => 'Contractor delivery is not available for POS orders.',
                ]);
            }
            $this->authorizeLocation($employee, (int) $order->assigned_location_id);
            $attemptCount = DB::table('delivery_attempts')
                ->where('order_id', $orderId)
                ->count();

            if ($order->status === 'ready' && $attemptCount === 0) {
                $attemptNumber = 1;
            } elseif ($order->status === 'delivery_failed'
                && $attemptCount === 1) {
                if (! $employee->hasRole('manager')) {
                    abort(403, 'Only a Manager may authorize a second delivery attempt.');
                }
                $lastAttempt = DB::table('delivery_attempts')
                    ->where('order_id', $orderId)
                    ->where('attempt_number', 1)
                    ->lockForUpdate()
                    ->first();
                if (! $lastAttempt || $lastAttempt->outcome !== 'failed') {
                    throw ValidationException::withMessages([
                        'delivery_attempt' => 'The first delivery attempt must have failed before redelivery.',
                    ]);
                }
                $attemptNumber = 2;
            } else {
                throw ValidationException::withMessages([
                    'order' => 'A contractor cannot be assigned for the current order status.',
                ]);
            }

            $attemptId = DB::table('delivery_attempts')->insertGetId([
                'order_id' => $orderId,
                'attempt_number' => $attemptNumber,
                'outcome' => null,
                'failure_reason' => null,
                'recorded_by_employee_id' => null,
                'recorded_at' => null,
                'created_at' => now(),
            ]);
            $assignmentId = DB::table('delivery_contractor_assignments')->insertGetId([
                'delivery_attempt_id' => $attemptId,
                'order_id' => $orderId,
                'contractor_full_name' => trim($contractor['contractor_full_name']),
                'contractor_mobile_number' => trim($contractor['contractor_mobile_number']),
                'vehicle_type' => isset($contractor['vehicle_type'])
                    ? trim($contractor['vehicle_type'])
                    : null,
                'vehicle_plate_number' => isset($contractor['vehicle_plate_number'])
                    ? trim($contractor['vehicle_plate_number'])
                    : null,
                'assigning_employee_id' => $employee->id,
                'assigned_at' => now(),
                'pickup_recorded_by_employee_id' => null,
                'pickup_recorded_at' => null,
            ]);

            if ($attemptNumber === 2) {
                $this->changeStatus(
                    $order,
                    'ready',
                    $employee,
                    'Manager authorized the second delivery attempt',
                );
            }

            return [
                'delivery_attempt_id' => $attemptId,
                'contractor_assignment_id' => $assignmentId,
                'attempt_number' => $attemptNumber,
                'order_status' => $attemptNumber === 2 ? 'ready' : $order->status,
            ];
        });
    }

    public function recordPickup(int $attemptId, Employee $employee): array
    {
        return DB::transaction(function () use ($attemptId, $employee): array {
            $attemptReference = DB::table('delivery_attempts')->where('id', $attemptId)->first();
            if (! $attemptReference) {
                abort(404);
            }
            $order = $this->lockOrder((int) $attemptReference->order_id);
            $this->authorizeLocation($employee, (int) $order->assigned_location_id);
            $attempt = DB::table('delivery_attempts')
                ->where('id', $attemptId)
                ->lockForUpdate()
                ->first();
            $assignment = DB::table('delivery_contractor_assignments')
                ->where('delivery_attempt_id', $attemptId)
                ->lockForUpdate()
                ->first();

            if (! $attempt || ! $assignment
                || $attempt->outcome !== null
                || $order->status !== 'ready'
                || DB::table('delivery_attempts')
                    ->where('order_id', $order->id)
                    ->where('attempt_number', '>', $attempt->attempt_number)
                    ->exists()
                || $assignment->pickup_recorded_at !== null) {
                throw ValidationException::withMessages([
                    'delivery_attempt' => 'Contractor pickup cannot be recorded for this attempt.',
                ]);
            }

            $pickedUpAt = now();
            DB::table('delivery_contractor_assignments')
                ->where('id', $assignment->id)
                ->update([
                    'pickup_recorded_by_employee_id' => $employee->id,
                    'pickup_recorded_at' => $pickedUpAt,
                ]);
            $this->changeStatus(
                $order,
                'out_for_delivery',
                $employee,
                'Contractor pickup handoff recorded',
            );

            return [
                'delivery_attempt_id' => $attemptId,
                'order_status' => 'out_for_delivery',
                'picked_up_at' => $pickedUpAt->toISOString(),
            ];
        });
    }

    public function recordOutcome(
        int $attemptId,
        Employee $employee,
        string $outcome,
        ?string $failureReason = null,
    ): array {
        return DB::transaction(function () use (
            $attemptId,
            $employee,
            $outcome,
            $failureReason,
        ): array {
            $attemptReference = DB::table('delivery_attempts')->where('id', $attemptId)->first();
            if (! $attemptReference) {
                abort(404);
            }
            $order = $this->lockOrder((int) $attemptReference->order_id);
            $this->authorizeLocation($employee, (int) $order->assigned_location_id);
            $attempt = DB::table('delivery_attempts')
                ->where('id', $attemptId)
                ->lockForUpdate()
                ->first();
            $assignment = DB::table('delivery_contractor_assignments')
                ->where('delivery_attempt_id', $attemptId)
                ->lockForUpdate()
                ->first();

            if (! $attempt
                || ! $assignment
                || $assignment->pickup_recorded_at === null
                || $attempt->outcome !== null
                || $order->status !== 'out_for_delivery') {
                throw ValidationException::withMessages([
                    'delivery_attempt' => 'A delivery outcome cannot be recorded for this attempt.',
                ]);
            }
            if (! in_array($outcome, ['successful', 'failed'], true)) {
                throw ValidationException::withMessages([
                    'outcome' => 'Outcome must be successful or failed.',
                ]);
            }
            if ($outcome === 'failed' && trim((string) $failureReason) === '') {
                throw ValidationException::withMessages([
                    'failure_reason' => 'A delivery failure reason is required.',
                ]);
            }

            DB::table('delivery_attempts')
                ->where('id', $attemptId)
                ->update([
                    'outcome' => $outcome,
                    'failure_reason' => $outcome === 'failed' ? trim((string) $failureReason) : null,
                    'recorded_by_employee_id' => $employee->id,
                    'recorded_at' => now(),
                ]);

            if ($outcome === 'failed') {
                $this->changeStatus(
                    $order,
                    'delivery_failed',
                    $employee,
                    trim((string) $failureReason),
                );
                $this->notifications->notifyCustomer(
                    (int) $order->id,
                    'delivery_failed',
                    'Delivery unsuccessful',
                    'Your delivery was unsuccessful. A Manager will review the order and decide whether to arrange another attempt or cancel it.',
                );
                $this->notifications->notifyStaffForOrder(
                    (int) $order->id,
                    'delivery_failed',
                    'Delivery attempt failed',
                    'A delivery attempt failed and requires Manager review.',
                );
            }

            return [
                'delivery_attempt_id' => $attemptId,
                'outcome' => $outcome,
                'order_status' => $outcome === 'failed' ? 'delivery_failed' : 'out_for_delivery',
            ];
        });
    }

    public function recordCustomerConfirmation(
        int $orderId,
        Employee $employee,
        string $contactMethod,
    ): array {
        return DB::transaction(function () use ($orderId, $employee, $contactMethod): array {
            $order = $this->lockOrder($orderId);
            $this->authorizeLocation($employee, (int) $order->assigned_location_id);
            $attempt = $this->successfulAttempt($orderId);
            if ($order->status !== 'out_for_delivery') {
                throw ValidationException::withMessages([
                    'order' => 'Customer receipt can only be confirmed for an out-for-delivery order.',
                ]);
            }

            $verificationId = DB::table('delivery_verifications')->insertGetId([
                'order_id' => $orderId,
                'delivery_attempt_id' => $attempt->id,
                'verification_type' => 'customer_confirmed',
                'contact_method' => trim($contactMethod),
                'recorded_by_employee_id' => $employee->id,
                'recorded_at' => now(),
            ]);
            $completed = $this->completeIfEligible($order, $employee);

            return [
                'delivery_verification_id' => $verificationId,
                'completed' => $completed,
            ];
        });
    }

    public function recordProofProvided(int $orderId, Employee $employee): array
    {
        return DB::transaction(function () use ($orderId, $employee): array {
            $order = $this->lockOrder($orderId);
            if (! $employee->hasRole('cashier')) {
                abort(403, 'Only a Cashier may record that external proof was provided.');
            }
            $this->authorizeLocation($employee, (int) $order->assigned_location_id);
            $attempt = $this->successfulAttempt($orderId);
            if ($order->status !== 'out_for_delivery'
                || DB::table('delivery_verifications')
                    ->where('order_id', $orderId)
                    ->where('verification_type', 'customer_confirmed')
                    ->exists()) {
                throw ValidationException::withMessages([
                    'order' => 'Proof fallback is unavailable for this order.',
                ]);
            }

            $verificationId = DB::table('delivery_verifications')->insertGetId([
                'order_id' => $orderId,
                'delivery_attempt_id' => $attempt->id,
                'verification_type' => 'proof_provided',
                'contact_method' => null,
                'recorded_by_employee_id' => $employee->id,
                'recorded_at' => now(),
            ]);

            return ['delivery_verification_id' => $verificationId];
        });
    }

    public function reviewProof(
        int $verificationId,
        Employee $manager,
        string $decision,
        ?string $reason,
    ): array {
        if ($manager->terminated_at !== null || ! $manager->hasRole('manager')) {
            abort(403, 'An active Manager account is required to review delivery proof.');
        }

        return DB::transaction(function () use (
            $verificationId,
            $manager,
            $decision,
            $reason,
        ): array {
            $reference = DB::table('delivery_verifications')
                ->where('id', $verificationId)
                ->first();
            if (! $reference) {
                abort(404);
            }
            $order = $this->lockOrder((int) $reference->order_id);
            $verification = DB::table('delivery_verifications')
                ->where('id', $verificationId)
                ->lockForUpdate()
                ->first();
            $this->authorizeLocation($manager, (int) $order->assigned_location_id);
            if ($decision === 'rejected' && trim((string) $reason) === '') {
                throw ValidationException::withMessages([
                    'reason' => 'A reason is required when proof review is rejected.',
                ]);
            }
            if (! $verification
                || $verification->verification_type !== 'proof_provided'
                || $order->status !== 'out_for_delivery'
                || ! $this->hasSuccessfulAttempt((int) $order->id)
                || DB::table('delivery_verification_reviews')
                    ->where('delivery_verification_id', $verificationId)
                    ->exists()) {
                throw ValidationException::withMessages([
                    'delivery_verification' => 'This proof record cannot be reviewed.',
                ]);
            }
            if (! in_array($decision, ['approved', 'rejected'], true)) {
                throw ValidationException::withMessages([
                    'decision' => 'Decision must be approved or rejected.',
                ]);
            }

            DB::table('delivery_verification_reviews')->insert([
                'delivery_verification_id' => $verificationId,
                'manager_employee_id' => $manager->id,
                'decision' => $decision,
                'reason' => $decision === 'rejected' ? trim((string) $reason) : null,
                'decided_at' => now(),
            ]);
            $completed = $decision === 'approved'
                ? $this->completeIfEligible($order, $manager)
                : false;

            return [
                'decision' => $decision,
                'completed' => $completed,
            ];
        });
    }

    public function completeIfEligible(object $order, Employee $employee): bool
    {
        if ($order->status !== 'out_for_delivery' || $order->payment_status !== 'paid') {
            return false;
        }

        $customerConfirmed = DB::table('delivery_verifications')
            ->where('order_id', $order->id)
            ->where('verification_type', 'customer_confirmed')
            ->exists();
        $managerApprovedProof = DB::table('delivery_verifications')
            ->join(
                'delivery_verification_reviews',
                'delivery_verification_reviews.delivery_verification_id',
                '=',
                'delivery_verifications.id',
            )
            ->where('delivery_verifications.order_id', $order->id)
            ->where('delivery_verifications.verification_type', 'proof_provided')
            ->where('delivery_verification_reviews.decision', 'approved')
            ->exists();

        if (! $customerConfirmed && ! $managerApprovedProof) {
            return false;
        }

        $this->changeStatus($order, 'completed', $employee, 'Delivery completion verified');
        $this->notifications->notifyCustomer(
            (int) $order->id,
            'order_completed',
            'Order completed',
            'Your order has been delivered and completed.',
        );
        $this->notifications->notifyStaffForOrder(
            (int) $order->id,
            'order_completed',
            'Order completed',
            'The order was delivered and completion was verified.',
        );

        return true;
    }

    private function successfulAttempt(int $orderId): object
    {
        $attempt = DB::table('delivery_attempts')
            ->where('order_id', $orderId)
            ->where('outcome', 'successful')
            ->orderByDesc('attempt_number')
            ->first();
        if (! $attempt) {
            throw ValidationException::withMessages([
                'delivery_attempt' => 'A contractor must report successful delivery first.',
            ]);
        }

        return $attempt;
    }

    private function hasSuccessfulAttempt(int $orderId): bool
    {
        return DB::table('delivery_attempts')
            ->where('order_id', $orderId)
            ->where('outcome', 'successful')
            ->exists();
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
            abort(403, 'A terminated employee account cannot access delivery operations.');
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
        Employee $employee,
        string $reason,
    ): void {
        DB::table('orders')
            ->where('id', $order->id)
            ->update([
                'status' => $toStatus,
                'completed_at' => $toStatus === 'completed' ? now() : $order->completed_at,
                'updated_at' => now(),
            ]);
        DB::table('order_status_history')->insert([
            'order_id' => $order->id,
            'from_status' => $order->status,
            'to_status' => $toStatus,
            'actor_user_id' => $employee->user_id,
            'actor_employee_id' => $employee->id,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
        $order->status = $toStatus;
    }
}
