<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Promotion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PromotionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->requireManager($request);

        return response()->json([
            'promotions' => Promotion::query()
                ->withCount('usages')
                ->with([
                    'products:id,name',
                    'eligibleCustomers:id,full_name,mobile_number',
                ])
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function usages(Request $request, Promotion $promotion): JsonResponse
    {
        $this->requireManager($request);
        $filters = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $usages = DB::table('promotion_usages')
            ->join('orders', 'orders.id', '=', 'promotion_usages.order_id')
            ->join('customer_profiles', 'customer_profiles.id', '=', 'promotion_usages.customer_profile_id')
            ->join('order_promotions', function ($join): void {
                $join->on('order_promotions.order_id', '=', 'promotion_usages.order_id')
                    ->on('order_promotions.promotion_id', '=', 'promotion_usages.promotion_id');
            })
            ->where('promotion_usages.promotion_id', $promotion->id)
            ->orderByDesc('promotion_usages.used_at')
            ->orderByDesc('promotion_usages.id')
            ->paginate($filters['per_page'] ?? 25, [
                'promotion_usages.id',
                'promotion_usages.order_id',
                'promotion_usages.used_at',
                'orders.order_number',
                'orders.status as order_status',
                'orders.final_total_snapshot',
                'customer_profiles.full_name as customer_name',
                'order_promotions.type_snapshot',
                'order_promotions.discount_amount_snapshot',
            ])
            ->withQueryString();

        return response()->json(['usages' => $usages]);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->requireManager($request);
        $data = $this->validated($request);

        $promotion = DB::transaction(function () use ($data, $employee): Promotion {
            $promotion = Promotion::create($this->attributes($data, $employee));
            $this->syncEligibility($promotion, $data);

            return $promotion->load([
                'products:id,name',
                'eligibleCustomers:id,full_name,mobile_number',
            ]);
        });

        return response()->json(['promotion' => $promotion], 201);
    }

    public function update(Request $request, Promotion $promotion): JsonResponse
    {
        $employee = $this->requireManager($request);
        $data = $this->validated($request, $promotion);

        $promotion = DB::transaction(function () use ($promotion, $data, $employee): Promotion {
            $locked = Promotion::query()->whereKey($promotion->id)->lockForUpdate()->firstOrFail();
            $attributes = $this->attributes($data, $employee);
            unset($attributes['created_by_employee_id']);
            $locked->update($attributes);
            $this->syncEligibility($locked, $data);

            return $locked->load([
                'products:id,name',
                'eligibleCustomers:id,full_name,mobile_number',
            ]);
        });

        return response()->json(['promotion' => $promotion]);
    }

    private function validated(Request $request, ?Promotion $promotion = null): array
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => mb_strtoupper(trim($request->input('code')))]);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', 'in:product,free_delivery'],
            'discount_type' => ['required', 'in:percentage,fixed_amount,free_delivery'],
            'discount_value' => ['required', 'numeric', 'min:0'],
            'maximum_discount' => ['nullable', 'numeric', 'gt:0'],
            'minimum_eligible_subtotal' => ['required', 'numeric', 'min:0'],
            'total_usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_customer_usage_limit' => ['nullable', 'integer', 'min:1'],
            'customer_scope' => ['required', 'in:all,selected'],
            'eligible_customer_ids' => ['array'],
            'eligible_customer_ids.*' => ['integer', 'distinct', 'exists:customer_profiles,id'],
            'eligible_product_ids' => ['array'],
            'eligible_product_ids.*' => ['integer', 'distinct', 'exists:products,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'is_active' => ['required', 'boolean'],
        ]);

        $data['code'] = mb_strtoupper(trim($data['code']));
        if ($data['code'] === '') {
            throw ValidationException::withMessages([
                'code' => 'A non-empty promotion code is required.',
            ]);
        }
        $existingCode = DB::table('promotions')
            ->where('code', $data['code'])
            ->when($promotion, fn ($query) => $query->where('id', '<>', $promotion->id))
            ->exists();
        if ($existingCode) {
            throw ValidationException::withMessages([
                'code' => 'This promotion code is already in use.',
            ]);
        }

        $isProduct = $data['type'] === 'product';
        $validDiscount = $isProduct
            ? in_array($data['discount_type'], ['percentage', 'fixed_amount'], true)
            : $data['discount_type'] === 'free_delivery';
        if (! $validDiscount) {
            throw ValidationException::withMessages([
                'discount_type' => 'The discount type does not match the promotion type.',
            ]);
        }

        if ($isProduct && (float) $data['discount_value'] <= 0) {
            throw ValidationException::withMessages([
                'discount_value' => 'Product discounts must be greater than zero.',
            ]);
        }
        if ($isProduct && $data['discount_type'] === 'percentage'
            && ((float) $data['discount_value'] > 100 || ! isset($data['maximum_discount']))) {
            throw ValidationException::withMessages([
                'maximum_discount' => 'Percentage promotions require a maximum discount and cannot exceed 100 percent.',
            ]);
        }
        if ($isProduct && $data['discount_type'] === 'fixed_amount'
            && isset($data['maximum_discount'])) {
            throw ValidationException::withMessages([
                'maximum_discount' => 'Fixed-amount promotions cannot set a maximum discount.',
            ]);
        }
        if (! $isProduct && (float) $data['discount_value'] !== 0.0) {
            throw ValidationException::withMessages([
                'discount_value' => 'Free-delivery promotions use a zero discount value.',
            ]);
        }
        if ($isProduct && empty($data['eligible_product_ids'])) {
            throw ValidationException::withMessages([
                'eligible_product_ids' => 'Select at least one product for a product promotion.',
            ]);
        }
        if (! $isProduct && ! empty($data['eligible_product_ids'])) {
            throw ValidationException::withMessages([
                'eligible_product_ids' => 'Free-delivery promotions cannot select products.',
            ]);
        }
        if ($data['customer_scope'] === 'selected' && empty($data['eligible_customer_ids'])) {
            throw ValidationException::withMessages([
                'eligible_customer_ids' => 'Select at least one customer for a customer-restricted promotion.',
            ]);
        }
        if ($data['customer_scope'] === 'all' && ! empty($data['eligible_customer_ids'])) {
            throw ValidationException::withMessages([
                'eligible_customer_ids' => 'Customer IDs are only allowed for selected-customer promotions.',
            ]);
        }

        return $data;
    }

    private function attributes(array $data, Employee $employee): array
    {
        return [
            'code' => $data['code'],
            'name' => trim($data['name']),
            'type' => $data['type'],
            'discount_type' => $data['discount_type'],
            'discount_value' => $data['discount_value'],
            'maximum_discount' => $data['maximum_discount'] ?? null,
            'minimum_eligible_subtotal' => $data['minimum_eligible_subtotal'],
            'total_usage_limit' => $data['total_usage_limit'] ?? null,
            'per_customer_usage_limit' => $data['per_customer_usage_limit'] ?? null,
            'customer_scope' => $data['customer_scope'],
            'starts_at' => Carbon::parse($data['starts_at'], 'Asia/Manila')->utc(),
            'ends_at' => isset($data['ends_at'])
                ? Carbon::parse($data['ends_at'], 'Asia/Manila')->utc()
                : null,
            'is_active' => $data['is_active'],
            'online_only' => true,
            'created_by_employee_id' => $employee->id,
        ];
    }

    private function syncEligibility(Promotion $promotion, array $data): void
    {
        $promotion->products()->sync($data['eligible_product_ids'] ?? []);
        $promotion->eligibleCustomers()->sync($data['eligible_customer_ids'] ?? []);
    }

    private function requireManager(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee && $employee->terminated_at === null && $employee->hasRole('manager'),
            403,
        );

        return $employee;
    }
}
