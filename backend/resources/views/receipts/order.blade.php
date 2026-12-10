<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Receipt {{ $order->order_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #202020; font-size: 12px; }
        h1, h2 { margin: 0 0 8px; }
        h1 { font-size: 22px; }
        h2 { font-size: 15px; margin-top: 20px; }
        .muted { color: #666; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th, td { border-bottom: 1px solid #ddd; padding: 7px 5px; text-align: left; }
        .amount { text-align: right; white-space: nowrap; }
        .totals { width: 55%; margin-left: auto; }
        .totals td { border: 0; }
        .total { font-weight: bold; border-top: 1px solid #222 !important; }
    </style>
</head>
<body>
    <h1>MJ's Shawarma</h1>
    <div class="muted">Digital order receipt</div>
    <p>
        <strong>Order:</strong> {{ $order->order_number }}<br>
        <strong>Submitted:</strong> {{ $order->submitted_at?->setTimezone('Asia/Manila')->format('Y-m-d H:i:s') }} Asia/Manila<br>
        <strong>Completed:</strong> {{ $order->completed_at?->setTimezone('Asia/Manila')->format('Y-m-d H:i:s') ?? '-' }} Asia/Manila<br>
        <strong>Status:</strong> {{ str_replace('_', ' ', ucfirst($order->status)) }}
    </p>

    <h2>Items</h2>
    <table>
        <thead>
            <tr>
                <th>Product</th>
                <th>Qty</th>
                <th class="amount">Unit price</th>
                <th class="amount">Line total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                <tr>
                    <td>{{ $item->product_name_snapshot }}</td>
                    <td>{{ $item->quantity }}</td>
                    <td class="amount">PHP {{ $item->unit_price_snapshot }}</td>
                    <td class="amount">PHP {{ $item->line_total_snapshot }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($promotions->isNotEmpty())
        <h2>Promotions</h2>
        <table>
            <thead>
                <tr><th>Promotion</th><th class="amount">Discount</th></tr>
            </thead>
            <tbody>
                @foreach ($promotions as $promotion)
                    <tr>
                        <td>{{ $promotion->name_snapshot }} ({{ $promotion->code_snapshot }})</td>
                        <td class="amount">PHP {{ $promotion->discount_amount_snapshot }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="totals">
        <tbody>
            <tr><td>Food subtotal</td><td class="amount">PHP {{ $order->subtotal_snapshot }}</td></tr>
            <tr><td>Product discounts</td><td class="amount">- PHP {{ $order->product_discount_snapshot }}</td></tr>
            <tr><td>Delivery fee</td><td class="amount">PHP {{ $order->delivery_fee_snapshot }}</td></tr>
            <tr><td>Free-delivery discount</td><td class="amount">- PHP {{ $order->free_delivery_discount_snapshot }}</td></tr>
            <tr class="total"><td>Order total</td><td class="amount">PHP {{ $order->final_total_snapshot }}</td></tr>
            @if ($payment->method === 'cash')
                <tr><td>Cash received</td><td class="amount">PHP {{ $payment->cash_received }}</td></tr>
                <tr><td>Change</td><td class="amount">PHP {{ $payment->change_amount }}</td></tr>
            @endif
        </tbody>
    </table>

    <h2>Payment</h2>
    <p>
        <strong>Method:</strong> {{ $payment->method === 'cod' ? 'CASH ON DELIVERY' : ($payment->method === 'gcash' ? 'GCASH' : strtoupper((string) $payment->method)) }}<br>
        <strong>Payment status:</strong> {{ str_replace('_', ' ', ucfirst($payment->status)) }}<br>
        <strong>Original amount:</strong> PHP {{ $payment->original_amount }}
    </p>
    @if ($paymentAttempts->isNotEmpty())
        <table>
            <thead>
                <tr><th>Attempt</th><th>Reference</th><th>Amount</th><th>Submitted</th><th>Reviewed</th><th>Reason</th></tr>
            </thead>
            <tbody>
                @foreach ($paymentAttempts as $attempt)
                    <tr>
                        <td>{{ str_replace('_', ' ', ucfirst($attempt->status)) }}</td>
                        <td>{{ $attempt->gcash_reference ?? '-' }}</td>
                        <td class="amount">PHP {{ $attempt->submitted_amount }}</td>
                        <td>{{ $attempt->submitted_at }}</td>
                        <td>{{ $attempt->reviewed_at ?? '-' }}</td>
                        <td>{{ $attempt->rejection_reason ?? '-' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
