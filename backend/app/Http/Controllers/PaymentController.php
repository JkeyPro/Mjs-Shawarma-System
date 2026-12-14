<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Services\DeliveryService;
use App\Services\InventoryReservationService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentController extends Controller
{
    public function __construct(
        private readonly InventoryReservationService $reservations,
        private readonly NotificationService $notifications,
        private readonly DeliveryService $delivery,
    ) {}

    public function instructions(): JsonResponse
    {
        $settings = DB::table('app_settings')
            ->whereIn('key', ['gcash_display_name', 'gcash_mobile_number'])
            ->pluck('value', 'key');
        $displayName = trim((string) ($settings['gcash_display_name'] ?? ''));
        $mobileNumber = trim((string) ($settings['gcash_mobile_number'] ?? ''));

        return response()->json([
            'configured' => $displayName !== '' && $mobileNumber !== '',
            'display_name' => $displayName !== '' ? $displayName : null,
            'mobile_number' => $mobileNumber !== '' ? $mobileNumber : null,
        ]);
    }

    public function submitGcash(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'gcash_reference' => ['required', 'string', 'max:128'],
            'evidence' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $profile = $request->user()?->customerProfile;
        abort_unless(
            $profile
                && $order->order_channel === 'online'
                && $order->customer_profile_id === $profile->id,
            403,
        );

        if ($order->status !== 'pending_payment'
            || $order->payment_status !== 'pending_verification'
            || $order->gcash_deadline_at === null
            || now()->gte($order->gcash_deadline_at)) {
            throw ValidationException::withMessages([
                'order' => 'GCash payment cannot be submitted for this order.',
            ]);
        }

        $attemptId = $this->persistGcashAttempt(
            $order,
            (int) $profile->id,
            null,
            trim($validated['gcash_reference']),
            $validated['evidence'],
            false,
        );

        return response()->json([
            'payment_attempt_id' => $attemptId,
            'status' => 'pending_verification',
        ], 201);
    }

    public function submitPosGcash(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'gcash_reference' => ['required', 'string', 'max:128'],
            'evidence' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $employee = $request->user()?->employee;
        abort_unless(
            $employee
                && $employee->terminated_at === null
                && $order->order_channel === 'pos',
            403,
        );
        if (! $employee->hasRole('manager')
            && ! $this->cashierCanReviewLocation($employee, new PaymentAttempt([
                'order_id' => $order->id,
            ]))) {
            abort(403, 'You are not authorized for this POS order location.');
        }

        $attemptId = $this->persistGcashAttempt(
            $order,
            null,
            $employee,
            trim($validated['gcash_reference']),
            $validated['evidence'],
            true,
        );

        return response()->json([
            'payment_attempt_id' => $attemptId,
            'status' => 'pending_verification',
        ], 201);
    }

    private function persistGcashAttempt(
        Order $order,
        ?int $customerProfileId,
        ?Employee $submitter,
        string $reference,
        UploadedFile $evidence,
        bool $allowPosRetry,
    ): int {
        $normalizedReference = mb_strtoupper(trim($reference));
        $evidencePath = $evidence->store("gcash-evidence/{$order->id}", 'local');
        if ($evidencePath === false) {
            throw new \RuntimeException('GCash evidence could not be stored.');
        }
        $evidenceMetadata = json_encode([
            'disk' => 'local',
            'path' => $evidencePath,
            'mime_type' => $evidence->getMimeType(),
            'size' => $evidence->getSize(),
        ], JSON_THROW_ON_ERROR);

        $transactionCommitted = false;
        try {
            $attemptId = DB::transaction(function () use (
                $order,
                $customerProfileId,
                $submitter,
                $normalizedReference,
                $evidenceMetadata,
                $allowPosRetry,
            ): int {
                $lockedOrder = DB::table('orders')
                    ->where('id', $order->id)
                    ->lockForUpdate()
                    ->first();
                $expectedChannel = $allowPosRetry ? 'pos' : 'online';
                $allowedPaymentStatuses = $allowPosRetry
                    ? ['pending_verification', 'rejected']
                    : ['pending_verification'];
                if (! $lockedOrder
                    || $lockedOrder->order_channel !== $expectedChannel
                    || $lockedOrder->status !== 'pending_payment'
                    || ! in_array($lockedOrder->payment_status, $allowedPaymentStatuses, true)
                    || $lockedOrder->gcash_deadline_at === null
                    || now()->gte($lockedOrder->gcash_deadline_at)) {
                    throw ValidationException::withMessages([
                        'order' => 'GCash payment can no longer be submitted.',
                    ]);
                }

                $payment = DB::table('payments')
                    ->where('order_id', $order->id)
                    ->lockForUpdate()
                    ->first();
                if (! $payment || $payment->method !== 'gcash') {
                    throw ValidationException::withMessages([
                        'payment' => 'This order does not use manual GCash.',
                    ]);
                }

                if ($lockedOrder->payment_status === 'rejected') {
                    if (! $allowPosRetry || $payment->status !== 'rejected') {
                        throw ValidationException::withMessages([
                            'payment' => 'A new GCash attempt is not allowed for this order.',
                        ]);
                    }
                    DB::table('payments')
                        ->where('id', $payment->id)
                        ->update(['status' => 'pending_verification', 'updated_at' => now()]);
                    DB::table('orders')
                        ->where('id', $order->id)
                        ->update(['payment_status' => 'pending_verification', 'updated_at' => now()]);
                }

                $existingReference = DB::table('payment_attempts')
                    ->whereRaw('btrim(upper(gcash_reference)) = ?', [$normalizedReference])
                    ->exists();
                if ($existingReference) {
                    throw ValidationException::withMessages([
                        'gcash_reference' => 'This GCash reference number has already been used.',
                    ]);
                }

                $attemptId = DB::table('payment_attempts')->insertGetId([
                    'payment_id' => $payment->id,
                    'order_id' => $order->id,
                    'method' => 'gcash',
                    'status' => 'pending_verification',
                    'submitted_amount' => $payment->original_amount,
                    'gcash_reference' => $normalizedReference,
                    'evidence_metadata' => $evidenceMetadata,
                    'submitted_by_customer_profile_id' => $customerProfileId,
                    'submitted_by_employee_id' => $submitter?->id,
                    'submitted_at' => now(),
                    'reviewed_by_employee_id' => null,
                    'reviewed_location_id' => null,
                    'reviewed_at' => null,
                    'rejection_reason' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->notifications->notifyStaffForOrder(
                    (int) $order->id,
                    'gcash_submitted',
                    'GCash payment submitted',
                    'A GCash payment attempt was submitted for review.',
                );

                return $attemptId;
            });
            $transactionCommitted = true;
        } finally {
            if (! $transactionCommitted && ! Storage::disk('local')->delete($evidencePath)) {
                report(new \RuntimeException('Failed to remove uncommitted GCash evidence.'));
            }
        }

        return $attemptId;
    }

    public function downloadGcashEvidence(
        Request $request,
        PaymentAttempt $paymentAttempt,
    ): StreamedResponse {
        $paymentAttempt->loadMissing('order');
        $user = $request->user();
        $profile = $user?->customerProfile;
        $employee = $user?->employee;
        $isOwner = $profile
            && (int) $paymentAttempt->order->customer_profile_id === (int) $profile->id;
        $isAuthorizedStaff = $employee
            && $employee->terminated_at === null
            && ($employee->hasRole('manager')
                || $this->cashierCanReviewLocation($employee, $paymentAttempt));
        abort_unless($isOwner || $isAuthorizedStaff, 403);

        $metadata = json_decode((string) $paymentAttempt->evidence_metadata, true);
        $path = is_array($metadata) ? ($metadata['path'] ?? null) : null;
        abort_unless(
            is_array($metadata)
                && ($metadata['disk'] ?? null) === 'local'
                && is_string($path)
                && str_starts_with($path, "gcash-evidence/{$paymentAttempt->order_id}/")
                && ! str_contains($path, '..')
                && Storage::disk('local')->exists($path),
            404,
        );

        $response = Storage::disk('local')->download(
            $path,
            "gcash-payment-evidence-{$paymentAttempt->id}",
        );
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function approveGcash(Request $request, PaymentAttempt $paymentAttempt): JsonResponse
    {
        $employee = $request->user()?->employee;
        abort_unless($employee && $employee->terminated_at === null, 403);

        if (! $employee->hasRole('manager')
            && ! $this->cashierCanReviewLocation($employee, $paymentAttempt)) {
            abort(403, 'You are not authorized to review this GCash payment.');
        }

        $result = DB::transaction(function () use ($employee, $paymentAttempt): array {
            $attemptReference = DB::table('payment_attempts')
                ->where('id', $paymentAttempt->id)
                ->first();
            if (! $attemptReference) {
                throw ValidationException::withMessages([
                    'payment_attempt' => 'The payment attempt does not exist.',
                ]);
            }
            $order = DB::table('orders')
                ->where('id', $attemptReference->order_id)
                ->lockForUpdate()
                ->first();
            $attempt = DB::table('payment_attempts')
                ->where('id', $paymentAttempt->id)
                ->lockForUpdate()
                ->first();
            if (! $attempt || $attempt->status !== 'pending_verification') {
                throw ValidationException::withMessages([
                    'payment_attempt' => 'Only pending GCash attempts can be approved.',
                ]);
            }

            $payment = DB::table('payments')
                ->where('id', $attempt->payment_id)
                ->lockForUpdate()
                ->first();
            if (! $payment || ! $order
                || $order->status !== 'pending_payment'
                || $order->payment_status !== 'pending_verification'
                || $order->gcash_deadline_at === null
                || now()->gte($order->gcash_deadline_at)) {
                throw ValidationException::withMessages([
                    'payment_attempt' => 'The payment attempt is no longer approvable.',
                ]);
            }

            if ((string) $attempt->submitted_amount !== (string) $payment->original_amount) {
                throw ValidationException::withMessages([
                    'submitted_amount' => 'The submitted GCash amount does not match the order total.',
                ]);
            }

            $locationId = (int) $order->assigned_location_id;
            $reviewedLocation = $employee->hasRole('manager')
                ? $locationId
                : ($employee->isAssignedToLocation($locationId) ? $locationId : null);
            if (! $reviewedLocation) {
                abort(403, 'You are not authorized for this order location.');
            }

            DB::table('payment_attempts')
                ->where('id', $attempt->id)
                ->update([
                    'status' => 'approved',
                    'reviewed_by_employee_id' => $employee->id,
                    'reviewed_location_id' => $reviewedLocation,
                    'reviewed_at' => now(),
                    'updated_at' => now(),
                ]);
            DB::table('payments')
                ->where('id', $payment->id)
                ->update([
                    'status' => 'paid',
                    'remaining_refundable_amount' => $payment->original_amount,
                    'updated_at' => now(),
                ]);
            DB::table('orders')
                ->where('id', $order->id)
                ->update([
                    'status' => 'confirmed',
                    'payment_status' => 'paid',
                    'updated_at' => now(),
                ]);
            DB::table('order_status_history')->insert([
                'order_id' => $order->id,
                'from_status' => 'pending_payment',
                'to_status' => 'confirmed',
                'actor_user_id' => $employee->user_id,
                'actor_employee_id' => $employee->id,
                'reason' => 'GCash payment approved',
                'occurred_at' => now(),
            ]);
            $this->notifications->notifyCustomer(
                (int) $order->id,
                'payment_approved',
                'GCash payment approved',
                'Your GCash payment was approved and your order is confirmed.',
            );

            return ['status' => 'approved', 'order_status' => 'confirmed'];
        });

        return response()->json($result);
    }

    public function rejectGcash(Request $request, PaymentAttempt $paymentAttempt): JsonResponse
    {
        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:2000'],
        ]);

        $employee = $request->user()?->employee;
        abort_unless($employee && $employee->terminated_at === null, 403);
        if (! $employee->hasRole('manager')
            && ! $this->cashierCanReviewLocation($employee, $paymentAttempt)) {
            abort(403, 'You are not authorized to review this GCash payment.');
        }

        $result = DB::transaction(function () use ($employee, $paymentAttempt, $validated): array {
            $attemptReference = DB::table('payment_attempts')
                ->where('id', $paymentAttempt->id)
                ->first();
            if (! $attemptReference) {
                throw ValidationException::withMessages([
                    'payment_attempt' => 'The payment attempt does not exist.',
                ]);
            }
            $order = DB::table('orders')
                ->where('id', $attemptReference->order_id)
                ->lockForUpdate()
                ->first();
            $attempt = DB::table('payment_attempts')
                ->where('id', $paymentAttempt->id)
                ->lockForUpdate()
                ->first();
            if (! $attempt || $attempt->status !== 'pending_verification') {
                throw ValidationException::withMessages([
                    'payment_attempt' => 'Only pending GCash attempts can be rejected.',
                ]);
            }

            $payment = DB::table('payments')
                ->where('id', $attempt->payment_id)
                ->lockForUpdate()
                ->first();
            if (! $payment || ! $order
                || $order->status !== 'pending_payment'
                || $order->payment_status !== 'pending_verification') {
                throw ValidationException::withMessages([
                    'payment_attempt' => 'The payment attempt is invalid.',
                ]);
            }

            $locationId = (int) $order->assigned_location_id;
            if (! $employee->hasRole('manager')
                && ! $employee->isAssignedToLocation($locationId)) {
                abort(403, 'You are not authorized for this order location.');
            }

            DB::table('payment_attempts')
                ->where('id', $attempt->id)
                ->update([
                    'status' => 'rejected',
                    'rejection_reason' => $validated['rejection_reason'],
                    'reviewed_by_employee_id' => $employee->id,
                    'reviewed_location_id' => $locationId,
                    'reviewed_at' => now(),
                    'updated_at' => now(),
                ]);
            DB::table('payments')
                ->where('id', $payment->id)
                ->update([
                    'status' => 'rejected',
                    'remaining_refundable_amount' => '0.00',
                    'updated_at' => now(),
                ]);
            DB::table('orders')
                ->where('id', $order->id)
                ->update([
                    'payment_status' => 'rejected',
                    'updated_at' => now(),
                ]);

            if ($order->order_channel !== 'pos') {
                $this->reservations->releaseOrderReservations(
                    (int) $order->id,
                    'employee',
                    (int) $employee->id,
                    'GCash payment rejected',
                );
            }
            $this->notifications->notifyCustomer(
                (int) $order->id,
                'payment_rejected',
                'GCash payment needs attention',
                'Your GCash payment was rejected. Please review the payment status of your order.',
            );

            return ['status' => 'rejected'];
        });

        return response()->json($result);
    }

    public function confirmCod(Request $request, Order $order): JsonResponse
    {
        $employee = $request->user()?->employee;
        abort_unless($employee && $employee->terminated_at === null, 403);
        if (! $employee->hasRole('manager')
            && ! $employee->isAssignedToLocation($order->assigned_location_id)) {
            abort(403, 'You are not authorized for this order location.');
        }

        $confirmed = DB::transaction(function () use ($order, $employee): bool {
            $locked = DB::table('orders')
                ->where('id', $order->id)
                ->lockForUpdate()
                ->first();
            $payment = DB::table('payments')
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->first();
            if (! $locked || ! $payment
                || $payment->method !== 'cod'
                || $locked->status !== 'out_for_delivery'
                || $locked->payment_status !== 'unpaid') {
                throw ValidationException::withMessages([
                    'payment' => 'COD cash cannot be confirmed for this order.',
                ]);
            }
            if (! $employee->hasRole('manager')
                && ! $employee->isAssignedToLocation((int) $locked->assigned_location_id)) {
                abort(403, 'You are not authorized for this order location.');
            }
            if (! DB::table('delivery_attempts')
                ->where('order_id', $locked->id)
                ->where('outcome', 'successful')
                ->exists()) {
                throw ValidationException::withMessages([
                    'delivery_attempt' => 'COD collection can only be confirmed after successful delivery.',
                ]);
            }

            DB::table('payments')
                ->where('id', $payment->id)
                ->update([
                    'status' => 'paid',
                    'remaining_refundable_amount' => '0.00',
                    'updated_at' => now(),
                ]);
            DB::table('orders')
                ->where('id', $order->id)
                ->update([
                    'payment_status' => 'paid',
                    'updated_at' => now(),
                ]);

            $locked->payment_status = 'paid';
            $completed = $this->delivery->completeIfEligible($locked, $employee);
            $this->notifications->notifyCustomer(
                (int) $locked->id,
                'payment_cod_collected',
                'COD payment collected',
                'Cash payment for your order has been recorded.',
            );

            return $completed;
        });

        return response()->json([
            'confirmed' => true,
            'order_completed' => $confirmed,
            'payment_status' => 'paid',
        ]);
    }

    private function cashierCanReviewLocation(Employee $employee, PaymentAttempt $paymentAttempt): bool
    {
        if ($employee->terminated_at !== null || ! $employee->hasRole('cashier')) {
            return false;
        }

        $order = DB::table('orders')->where('id', $paymentAttempt->order_id)->first();

        return $order
            ? $employee->isAssignedToLocation((int) $order->assigned_location_id)
            : false;
    }
}
