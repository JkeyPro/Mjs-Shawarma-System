<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ManagerReportService
{
    public function dashboard(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): array
    {
        $completedSales = $this->completedSales($fromUtc, $toUtc)
            ->selectRaw(
                'COUNT(*)::bigint AS order_count,
                 COALESCE(SUM(orders.final_total_snapshot), 0)::text AS gross_amount_php,
                 COALESCE(SUM(refunds.refunded_amount), 0)::text AS refunded_amount_php,
                 COALESCE(SUM(
                    orders.final_total_snapshot - COALESCE(refunds.refunded_amount, 0)
                 ), 0)::text AS net_amount_php'
            )
            ->first();
        $refundsIssued = $this->issuedRefunds($fromUtc, $toUtc);
        $ordersByStatus = $this->ordersByStatus($fromUtc, $toUtc)->get();
        $deliveryByOutcome = $this->deliveryByOutcome($fromUtc, $toUtc)->get();
        $successfulAttempts = (int) ($deliveryByOutcome->firstWhere('outcome', 'successful')->attempt_count ?? 0);
        $failedAttempts = (int) ($deliveryByOutcome->firstWhere('outcome', 'failed')->attempt_count ?? 0);
        $concludedAttempts = $successfulAttempts + $failedAttempts;

        return [
            'orders' => [
                'submitted_count' => $ordersByStatus->sum('order_count'),
                'by_status_and_channel' => $ordersByStatus,
            ],
            'sales' => [
                'gross_completed_paid_order_count' => (int) $completedSales->order_count,
                'gross_completed_paid_amount_php' => $completedSales->gross_amount_php,
                'gross_completed_paid_basis' => 'orders.completed_at; completed orders with paid, partially_refunded, or refunded payments',
                'net_completed_paid_amount_php' => $completedSales->net_amount_php,
                'net_completed_paid_basis' => 'gross completed paid order value less all actually completed refunds for those orders, regardless of refund date',
                'refunds_issued_count' => (int) $refundsIssued->refund_count,
                'refunds_issued_amount_php' => $refundsIssued->amount_php,
                'refunds_issued_basis' => 'refunds.refunded_at; only status=refunded',
            ],
            'products' => $this->productPerformance($fromUtc, $toUtc)
                ->limit(10)
                ->get(),
            'promotions' => $this->promotionPerformance($fromUtc, $toUtc)
                ->limit(10)
                ->get(),
            'inventory' => $this->inventoryMovements($fromUtc, $toUtc)
                ->limit(10)
                ->get(),
            'locations' => $this->locationPerformance($fromUtc, $toUtc)
                ->limit(10)
                ->get(),
            'payments' => $this->paymentStatusSummary($fromUtc, $toUtc)->get(),
            'refunds' => [
                'requests_by_current_status' => $this->refundRequestsByStatus($fromUtc, $toUtc)->get(),
                'issued_count' => (int) $refundsIssued->refund_count,
                'issued_amount_php' => $refundsIssued->amount_php,
            ],
            'delivery' => [
                'attempts_by_outcome' => $deliveryByOutcome,
                'concluded_attempt_count' => $concludedAttempts,
                'successful_attempt_count' => $successfulAttempts,
                'success_rate_percent' => $concludedAttempts === 0
                    ? '0.00'
                    : number_format(($successfulAttempts * 100) / $concludedAttempts, 2, '.', ''),
            ],
        ];
    }

    public function rows(
        string $report,
        CarbonImmutable $fromUtc,
        CarbonImmutable $toUtc,
    ): Builder|Collection {
        return match ($report) {
            'sales' => $this->salesRows($fromUtc, $toUtc),
            'orders' => $this->ordersByStatus($fromUtc, $toUtc),
            'products' => $this->productPerformance($fromUtc, $toUtc),
            'promotions' => $this->promotionPerformance($fromUtc, $toUtc),
            'inventory' => $this->inventoryMovements($fromUtc, $toUtc),
            'locations' => $this->locationPerformance($fromUtc, $toUtc),
            'payments' => $this->paymentStatusSummary($fromUtc, $toUtc),
            'delivery' => $this->deliveryByOutcome($fromUtc, $toUtc),
            'refunds' => $this->refundRows($fromUtc, $toUtc),
        };
    }

    public function headers(string $report): array
    {
        return match ($report) {
            'sales' => ['measure', 'date_basis', 'record_count', 'amount_php', 'definition'],
            'orders' => ['order_status', 'channel', 'order_count'],
            'products' => ['product_id', 'product_name_snapshot', 'completed_order_count', 'quantity_sold', 'gross_item_amount_php'],
            'promotions' => ['promotion_id', 'code_snapshot', 'name_snapshot', 'type_snapshot', 'redemption_count', 'cancelled_or_expired_order_count', 'discount_amount_php'],
            'inventory' => ['inventory_account_id', 'inventory_owner', 'ingredient_id', 'ingredient_name', 'unit', 'transaction_type', 'ledger_entry_count', 'recorded_quantity_change', 'on_hand_quantity_delta'],
            'locations' => ['location_id', 'location_name', 'mobile_cart_id', 'mobile_cart_code', 'completed_order_count', 'gross_completed_sales_php'],
            'payments' => ['payment_method', 'current_payment_status', 'order_count', 'original_payment_amount_php'],
            'delivery' => ['outcome', 'attempt_count'],
            'refunds' => ['measure', 'date_basis', 'current_status', 'refund_count', 'amount_php'],
        };
    }

    public function reportNames(): array
    {
        return [
            'sales' => 'Sales',
            'orders' => 'Orders',
            'products' => 'Product performance',
            'promotions' => 'Promotion performance',
            'inventory' => 'Inventory movements',
            'locations' => 'Branch and mobile-cart performance',
            'payments' => 'Payment status',
            'delivery' => 'Delivery performance',
            'refunds' => 'Refunds',
        ];
    }

    private function salesRows(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Collection
    {
        $completedSales = $this->completedSales($fromUtc, $toUtc)
            ->selectRaw(
                'COUNT(*)::bigint AS record_count,
                 COALESCE(SUM(orders.final_total_snapshot), 0)::text AS gross_amount_php,
                 COALESCE(SUM(
                    orders.final_total_snapshot - COALESCE(refunds.refunded_amount, 0)
                 ), 0)::text AS net_amount_php'
            )
            ->first();
        $refunds = $this->issuedRefunds($fromUtc, $toUtc);

        return collect([
            (object) [
                'measure' => 'Gross completed paid order value',
                'date_basis' => 'orders.completed_at',
                'record_count' => (int) $completedSales->record_count,
                'amount_php' => $completedSales->gross_amount_php,
                'definition' => 'Final order snapshots for completed orders with captured payment; before refunds.',
            ],
            (object) [
                'measure' => 'Net completed paid order value',
                'date_basis' => 'orders.completed_at',
                'record_count' => (int) $completedSales->record_count,
                'amount_php' => $completedSales->net_amount_php,
                'definition' => 'Gross completed value less all actually completed refunds for those orders, regardless of refund date.',
            ],
            (object) [
                'measure' => 'Actual refunds issued',
                'date_basis' => 'refunds.refunded_at',
                'record_count' => (int) $refunds->refund_count,
                'amount_php' => $refunds->amount_php,
                'definition' => 'Refunds whose status is refunded; approval or processing is not counted.',
            ],
        ]);
    }

    private function ordersByStatus(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        return DB::table('orders')
            ->whereBetween('submitted_at', [$fromUtc, $toUtc])
            ->selectRaw('status AS order_status, order_channel AS channel, COUNT(*)::bigint AS order_count')
            ->groupBy('status', 'order_channel')
            ->orderBy('status')
            ->orderBy('order_channel');
    }

    private function completedPaidOrders(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        return DB::table('orders')
            ->join('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.status', 'completed')
            ->whereIn('payments.status', ['paid', 'partially_refunded', 'refunded'])
            ->whereBetween('orders.completed_at', [$fromUtc, $toUtc]);
    }

    private function completedSales(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        $refunds = DB::table('refunds')
            ->where('status', 'refunded')
            ->selectRaw('order_id, SUM(amount) AS refunded_amount')
            ->groupBy('order_id');

        return $this->completedPaidOrders($fromUtc, $toUtc)
            ->leftJoinSub($refunds, 'refunds', 'refunds.order_id', '=', 'orders.id');
    }

    private function productPerformance(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        return $this->completedPaidOrders($fromUtc, $toUtc)
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->selectRaw(
                'order_items.product_id,
                 order_items.product_name_snapshot,
                 COUNT(DISTINCT orders.id)::bigint AS completed_order_count,
                 COALESCE(SUM(order_items.quantity), 0)::bigint AS quantity_sold,
                 COALESCE(SUM(order_items.line_total_snapshot), 0)::text AS gross_item_amount_php'
            )
            ->groupBy('order_items.product_id', 'order_items.product_name_snapshot')
            ->orderByDesc('quantity_sold')
            ->orderBy('order_items.product_name_snapshot');
    }

    private function promotionPerformance(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        return DB::table('promotion_usages')
            ->join('orders', 'orders.id', '=', 'promotion_usages.order_id')
            ->join('order_promotions', function ($join): void {
                $join->on('order_promotions.order_id', '=', 'promotion_usages.order_id')
                    ->on('order_promotions.promotion_id', '=', 'promotion_usages.promotion_id');
            })
            ->whereBetween('promotion_usages.used_at', [$fromUtc, $toUtc])
            ->selectRaw(
                'promotion_usages.promotion_id,
                 order_promotions.code_snapshot,
                 order_promotions.name_snapshot,
                 order_promotions.type_snapshot,
                 COUNT(*)::bigint AS redemption_count,
                 COUNT(*) FILTER (WHERE orders.status IN (\'cancelled\', \'expired\'))::bigint
                    AS cancelled_or_expired_order_count,
                 COALESCE(SUM(order_promotions.discount_amount_snapshot), 0)::text
                    AS discount_amount_php'
            )
            ->groupBy(
                'promotion_usages.promotion_id',
                'order_promotions.code_snapshot',
                'order_promotions.name_snapshot',
                'order_promotions.type_snapshot',
            )
            ->orderByDesc('redemption_count')
            ->orderBy('order_promotions.code_snapshot');
    }

    private function inventoryMovements(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        return DB::table('inventory_transactions')
            ->join('inventory_accounts', 'inventory_accounts.id', '=', 'inventory_transactions.inventory_account_id')
            ->join('ingredients', 'ingredients.id', '=', 'inventory_transactions.ingredient_id')
            ->leftJoin('locations', 'locations.id', '=', 'inventory_accounts.location_id')
            ->leftJoin('mobile_carts', 'mobile_carts.id', '=', 'inventory_accounts.mobile_cart_id')
            ->whereBetween('inventory_transactions.occurred_at', [$fromUtc, $toUtc])
            ->selectRaw(
                'inventory_accounts.id AS inventory_account_id,
                 COALESCE(locations.name, mobile_carts.asset_code) AS inventory_owner,
                 ingredients.id AS ingredient_id,
                 ingredients.name AS ingredient_name,
                 ingredients.unit,
                 inventory_transactions.transaction_type,
                 COUNT(*)::bigint AS ledger_entry_count,
                 COALESCE(SUM(inventory_transactions.quantity_change), 0)::text
                    AS recorded_quantity_change,
                 COALESCE(SUM(
                    inventory_transactions.on_hand_after - inventory_transactions.on_hand_before
                 ), 0)::text AS on_hand_quantity_delta'
            )
            ->groupBy(
                'inventory_accounts.id',
                'locations.name',
                'mobile_carts.asset_code',
                'ingredients.id',
                'ingredients.name',
                'ingredients.unit',
                'inventory_transactions.transaction_type',
            )
            ->orderByDesc('ledger_entry_count')
            ->orderBy('inventory_accounts.id')
            ->orderBy('ingredients.name')
            ->orderBy('inventory_transactions.transaction_type');
    }

    private function locationPerformance(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        return $this->completedPaidOrders($fromUtc, $toUtc)
            ->leftJoin('locations', 'locations.id', '=', 'orders.assigned_location_id')
            ->leftJoin('mobile_carts', 'mobile_carts.id', '=', 'orders.assigned_mobile_cart_id')
            ->selectRaw(
                'orders.assigned_location_id AS location_id,
                 locations.name AS location_name,
                 orders.assigned_mobile_cart_id AS mobile_cart_id,
                 mobile_carts.asset_code AS mobile_cart_code,
                 COUNT(*)::bigint AS completed_order_count,
                 COALESCE(SUM(orders.final_total_snapshot), 0)::text
                    AS gross_completed_sales_php'
            )
            ->groupBy(
                'orders.assigned_location_id',
                'locations.name',
                'orders.assigned_mobile_cart_id',
                'mobile_carts.asset_code',
            )
            ->orderByRaw('SUM(orders.final_total_snapshot) DESC');
    }

    private function paymentStatusSummary(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        return DB::table('orders')
            ->join('payments', 'payments.order_id', '=', 'orders.id')
            ->whereBetween('orders.submitted_at', [$fromUtc, $toUtc])
            ->selectRaw(
                'payments.method AS payment_method,
                 payments.status AS current_payment_status,
                 COUNT(*)::bigint AS order_count,
                 COALESCE(SUM(payments.original_amount), 0)::text AS original_payment_amount_php'
            )
            ->groupBy('payments.method', 'payments.status')
            ->orderBy('payments.method')
            ->orderBy('payments.status');
    }

    private function deliveryByOutcome(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        return DB::table('delivery_attempts')
            ->whereNotNull('outcome')
            ->whereBetween('recorded_at', [$fromUtc, $toUtc])
            ->selectRaw('outcome, COUNT(*)::bigint AS attempt_count')
            ->groupBy('outcome')
            ->orderBy('outcome');
    }

    private function issuedRefunds(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): object
    {
        return DB::table('refunds')
            ->where('status', 'refunded')
            ->whereBetween('refunded_at', [$fromUtc, $toUtc])
            ->selectRaw(
                'COUNT(*)::bigint AS refund_count,
                 COALESCE(SUM(amount), 0)::text AS amount_php'
            )
            ->first();
    }

    private function refundRequestsByStatus(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Builder
    {
        return DB::table('refunds')
            ->whereBetween('requested_at', [$fromUtc, $toUtc])
            ->selectRaw(
                'status AS current_status,
                 COUNT(*)::bigint AS refund_count,
                 COALESCE(SUM(amount), 0)::text AS amount_php'
            )
            ->groupBy('status')
            ->orderBy('status');
    }

    private function refundRows(CarbonImmutable $fromUtc, CarbonImmutable $toUtc): Collection
    {
        $requests = $this->refundRequestsByStatus($fromUtc, $toUtc)
            ->get()
            ->map(static fn (object $row): object => (object) [
                'measure' => 'Refund requests',
                'date_basis' => 'refunds.requested_at',
                'current_status' => $row->current_status,
                'refund_count' => $row->refund_count,
                'amount_php' => $row->amount_php,
            ]);
        $issued = $this->issuedRefunds($fromUtc, $toUtc);
        $requests->push((object) [
            'measure' => 'Refunds actually issued',
            'date_basis' => 'refunds.refunded_at',
            'current_status' => 'refunded',
            'refund_count' => $issued->refund_count,
            'amount_php' => $issued->amount_php,
        ]);

        return $requests;
    }
}
