<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Refund;
use App\Services\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RefundController extends Controller
{
    public function __construct(
        private readonly RefundService $refunds,
    ) {}

    public function request(Request $request, int $order): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:2', 'gt:0'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $result = $this->refunds->request(
            $order,
            $this->manager($request),
            (string) $validated['amount'],
            $validated['reason'],
        );

        return response()->json(['refund' => $result], 201);
    }

    public function approve(Request $request, Refund $refund): JsonResponse
    {
        return response()->json([
            'refund' => $this->refunds->approve((int) $refund->id, $this->manager($request)),
        ]);
    }

    public function reject(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'refund' => $this->refunds->reject(
                (int) $refund->id,
                $this->manager($request),
                $validated['reason'],
            ),
        ]);
    }

    public function startProcessing(Request $request, Refund $refund): JsonResponse
    {
        return response()->json([
            'refund' => $this->refunds->startProcessing((int) $refund->id, $this->manager($request)),
        ]);
    }

    public function complete(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate([
            'actual_gcash_refund_reference' => ['required', 'string', 'max:128'],
            'completion_evidence_metadata' => ['required', 'string', 'max:10000'],
        ]);

        return response()->json([
            'refund' => $this->refunds->complete(
                (int) $refund->id,
                $this->manager($request),
                $validated['actual_gcash_refund_reference'],
                $validated['completion_evidence_metadata'],
            ),
        ]);
    }

    public function fail(Request $request, Refund $refund): JsonResponse
    {
        $validated = $request->validate([
            'failure_reason' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'refund' => $this->refunds->fail(
                (int) $refund->id,
                $this->manager($request),
                $validated['failure_reason'],
            ),
        ]);
    }

    private function manager(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee && $employee->terminated_at === null && $employee->hasRole('manager'),
            403,
        );

        return $employee;
    }
}
