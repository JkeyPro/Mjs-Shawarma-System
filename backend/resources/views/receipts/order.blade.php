<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Receipt {{ $order->order_number }}</title>
    <style>
        @page { margin: 8mm; }
        * { box-sizing: border-box; }
        body { width: 72mm; margin: 0 auto; color: #292522; font: 10px DejaVu Sans, sans-serif; }
        h1, h2, p { margin: 0; }
        .brand { text-align: center; }
        .logo { display: block; width: 42px; height: 42px; margin: 0 auto 7px; }
        h1 { font-size: 16px; font-weight: 800; }
        .tagline { margin-top: 4px; color: #827872; font-size: 10px; }
        .rule { height: 1px; margin: 11px 0; border: 0; background: #e9ddd2; }
        table { width: 100%; border-collapse: collapse; }
        .meta td { padding: 3px 0; vertical-align: top; }
        .meta td:last-child, .item td:last-child, .item td:nth-child(2), .totals td:last-child { text-align: right; }
        .meta td:last-child { color: #766c66; white-space: nowrap; }
        .meta .receipt-number { font-weight: bold; overflow-wrap: anywhere; }
        .items-head th { padding: 2px 0 6px; color: #8b817a; font-size: 8px; text-align: left; }
        .items-head th:nth-child(2), .items-head th:last-child { text-align: right; }
        .item td { padding: 6px 0; vertical-align: top; }
        .item td:nth-child(2) { width: 12%; }
        .item td:last-child { width: 28%; white-space: nowrap; }
        .totals td { padding: 4px 0; color: #766c66; }
        .totals td:first-child { width: 62%; }
        .totals .grand td { padding-top: 6px; color: #292522; font-size: 13px; font-weight: bold; }
        .totals .grand td:last-child { color: #ed0808; }
        .totals .change td { color: #16804c; font-weight: bold; }
        .thanks { margin-top: 18px; text-align: center; line-height: 1.6; }
        .thanks span { color: #908680; font-size: 9px; }
    </style>
</head>
<body>
    <header class="brand">
        <img class="logo" src="data:image/png;base64,{{ $logoBase64 }}" alt="MJ's Shawarma">
        <h1>MJ'S SHAWARMA</h1>
        <p class="tagline">Main Branch · Always Best</p>
    </header>
    <hr class="rule">
    <table class="meta">
        <tr><td class="receipt-number">RECEIPT #{{ ltrim((string) $order->order_number, '#') }}</td><td>{{ ($order->completed_at ?? $order->submitted_at)?->setTimezone('Asia/Manila')->format('m/d/Y, g:i:s A') }}</td></tr>
        <tr><td>{{ $order->order_channel === 'online' ? 'Online customer' : 'Walk-in customer' }}</td><td>{{ $payment->method === 'cod' ? 'CASH ON DELIVERY' : ($payment->method === 'gcash' ? 'GCASH' : strtoupper((string) $payment->method)) }}</td></tr>
    </table>
    <hr class="rule">
    <table>
        <thead class="items-head"><tr><th>ITEM</th><th>QTY</th><th>AMOUNT</th></tr></thead>
        <tbody>
        @foreach ($items as $item)
            <tr class="item"><td>{{ $item->product_name_snapshot }}</td><td>{{ $item->quantity }}</td><td>₱{{ number_format((float) $item->line_total_snapshot, 2) }}</td></tr>
        @endforeach
        </tbody>
    </table>
    <hr class="rule">
    <table class="totals">
        <tbody>
        @if ($order->order_channel === 'online')
            <tr><td>Item subtotal</td><td>₱{{ number_format((float) $order->subtotal_snapshot, 2) }}</td></tr>
            <tr><td>Delivery fee</td><td>₱{{ number_format((float) $order->delivery_fee_snapshot, 2) }}</td></tr>
            <tr class="grand"><td>TOTAL</td><td>₱{{ number_format((float) $order->final_total_snapshot, 2) }}</td></tr>
        @else
            <tr class="grand"><td>ITEM TOTAL</td><td>₱{{ number_format((float) $order->subtotal_snapshot, 2) }}</td></tr>
            @if ($payment->method === 'cash' && $payment->cash_received !== null)
                <tr><td>Cash received</td><td>₱{{ number_format((float) $payment->cash_received, 2) }}</td></tr>
                <tr class="change"><td>Change</td><td>₱{{ number_format((float) ($payment->change_amount ?? 0), 2) }}</td></tr>
            @endif
        @endif
        </tbody>
    </table>
    <p class="thanks"><strong>Thank you for choosing MJ's!</strong><br><span>Always Best. See you again soon.</span></p>
</body>
</html>
