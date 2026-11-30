<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PromotionService
{
    /**
     * @param  array<int, array{product_id: int, quantity: int, unit_price_cents: int}>  $items
     * @param  list<string>  $codes
     * @return array{
     *     product_discount_cents: int,
     *     free_delivery_discount_cents: int,
     *     snapshots: list<array<string, mixed>>,
     *     promotion_ids: list<int>
     * }
     */
    public function calculate(
        int $customerProfileId,
        array $items,
        array $codes,
        int $deliveryFeeCents,
        bool $lockPromotions = false,
    ): array {
        $normalizedCodes = array_map(
            static fn (string $code): string => mb_strtoupper(trim($code)),
            $codes,
        );
        if (count($normalizedCodes) > 2
            || count(array_unique($normalizedCodes)) !== count($normalizedCodes)
            || in_array('', $normalizedCodes, true)) {
            throw ValidationException::withMessages([
                'promotion_codes' => 'Provide at most one code per promotion type, without duplicates.',
            ]);
        }

        if ($normalizedCodes === []) {
            return [
                'product_discount_cents' => 0,
                'free_delivery_discount_cents' => 0,
                'snapshots' => [],
                'promotion_ids' => [],
            ];
        }

        $query = DB::table('promotions')
            ->whereIn('code', $normalizedCodes)
            ->orderBy('id');
        if ($lockPromotions) {
            $query->lockForUpdate();
        }
        /** @var Collection<int, object> $promotions */
        $promotions = $query->get();

        if ($promotions->count() !== count($normalizedCodes)) {
            throw ValidationException::withMessages([
                'promotion_codes' => 'One or more promotion codes are invalid.',
            ]);
        }

        $productDiscountCents = 0;
        $freeDeliveryDiscountCents = 0;
        $snapshots = [];
        $promotionIds = [];
        $seenTypes = [];
        $now = now();

        foreach ($promotions as $promotion) {
            $startsAt = Carbon::parse($promotion->starts_at);
            $endsAt = $promotion->ends_at === null
                ? null
                : Carbon::parse($promotion->ends_at);
            if (! $promotion->is_active
                || ! $promotion->online_only
                || $startsAt->gt($now)
                || ($endsAt !== null && $endsAt->lt($now))) {
                throw ValidationException::withMessages([
                    'promotion_codes' => 'A promotion is inactive or outside its valid dates.',
                ]);
            }

            if (isset($seenTypes[$promotion->type])) {
                throw ValidationException::withMessages([
                    'promotion_codes' => 'Only one promotion of each type may be applied.',
                ]);
            }
            $seenTypes[$promotion->type] = true;

            if ($promotion->customer_scope === 'selected'
                && ! DB::table('promotion_customers')
                    ->where('promotion_id', $promotion->id)
                    ->where('customer_profile_id', $customerProfileId)
                    ->exists()) {
                throw ValidationException::withMessages([
                    'promotion_codes' => 'This promotion is not available to this customer.',
                ]);
            }

            $usageCount = DB::table('promotion_usages')
                ->where('promotion_id', $promotion->id)
                ->count();
            if ($promotion->total_usage_limit !== null
                && $usageCount >= (int) $promotion->total_usage_limit) {
                throw ValidationException::withMessages([
                    'promotion_codes' => 'A promotion has reached its total usage limit.',
                ]);
            }

            $customerUsageCount = DB::table('promotion_usages')
                ->where('promotion_id', $promotion->id)
                ->where('customer_profile_id', $customerProfileId)
                ->count();
            if ($promotion->per_customer_usage_limit !== null
                && $customerUsageCount >= (int) $promotion->per_customer_usage_limit) {
                throw ValidationException::withMessages([
                    'promotion_codes' => 'A promotion has reached this customer\'s usage limit.',
                ]);
            }

            $eligibleProductIds = [];
            $eligibleSubtotalCents = 0;
            if ($promotion->type === 'product') {
                $eligibleProductIds = DB::table('promotion_products')
                    ->where('promotion_id', $promotion->id)
                    ->orderBy('product_id')
                    ->pluck('product_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                foreach ($items as $item) {
                    if (in_array($item['product_id'], $eligibleProductIds, true)) {
                        $eligibleSubtotalCents += $item['unit_price_cents'] * $item['quantity'];
                    }
                }
            } else {
                foreach ($items as $item) {
                    $eligibleSubtotalCents += $item['unit_price_cents'] * $item['quantity'];
                }
            }

            if ($eligibleSubtotalCents < $this->moneyToCents((string) $promotion->minimum_eligible_subtotal)) {
                throw ValidationException::withMessages([
                    'promotion_codes' => 'The eligible subtotal does not meet a promotion minimum.',
                ]);
            }

            if ($promotion->type === 'product') {
                if ($eligibleSubtotalCents <= 0) {
                    throw ValidationException::withMessages([
                        'promotion_codes' => 'A product promotion requires an eligible cart item.',
                    ]);
                }

                $discountCents = $promotion->discount_type === 'percentage'
                    ? intdiv(
                        $eligibleSubtotalCents * $this->moneyToCents((string) $promotion->discount_value) + 5000,
                        10000,
                    )
                    : $this->moneyToCents((string) $promotion->discount_value);
                if ($promotion->maximum_discount !== null) {
                    $discountCents = min(
                        $discountCents,
                        $this->moneyToCents((string) $promotion->maximum_discount),
                    );
                }
                $discountCents = min($discountCents, $eligibleSubtotalCents);
                $productDiscountCents += $discountCents;
            } else {
                $discountCents = $deliveryFeeCents;
                if ($discountCents <= 0) {
                    throw ValidationException::withMessages([
                        'promotion_codes' => 'Free delivery is not applicable to this address.',
                    ]);
                }
                $freeDeliveryDiscountCents += $discountCents;
            }

            $snapshots[] = [
                'promotion_id' => (int) $promotion->id,
                'code_snapshot' => $promotion->code,
                'name_snapshot' => $promotion->name,
                'type_snapshot' => $promotion->type,
                'discount_type_snapshot' => $promotion->discount_type,
                'discount_value_snapshot' => (string) $promotion->discount_value,
                'eligible_subtotal_snapshot' => $this->centsToMoney($eligibleSubtotalCents),
                'discount_amount_snapshot' => $this->centsToMoney($discountCents),
                'eligible_product_ids_snapshot' => $promotion->type === 'product'
                    ? json_encode($eligibleProductIds, JSON_THROW_ON_ERROR)
                    : null,
            ];
            $promotionIds[] = (int) $promotion->id;
        }

        return [
            'product_discount_cents' => $productDiscountCents,
            'free_delivery_discount_cents' => $freeDeliveryDiscountCents,
            'snapshots' => $snapshots,
            'promotion_ids' => $promotionIds,
        ];
    }

    private function moneyToCents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function centsToMoney(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
