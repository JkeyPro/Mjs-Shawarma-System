<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Receipt {{ $order->order_number }}</title>
    <style>
        @page { margin: 8mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #202020; font-size: 10px; margin: 0 auto; width: 72mm; }
        h1, h2, h3, p { margin: 0; }
        h1 { font-size: 16px; text-align: center; }
        h2 { font-size: 10px; text-align: center; letter-spacing: .08em; }
        .muted { color: #666; text-align: center; }
        .divider { border-top: 1px solid #bbb; margin: 10px 0; }
        .meta, .item, .total-row { display: table; width: 100%; table-layout: fixed; }
        .meta span, .item span, .total-row span { display: table-cell; vertical-align: top; }
        .meta span:last-child, .item span:nth-child(2), .item span:last-child, .total-row span:last-child { text-align: right; }
        .meta { color: #555; margin: 4px 0; }
        .meta strong { color: #202020; }
        .items-header { color: #666; font-size: 8px; font-weight: bold; }
        .item { padding: 4px 0; }
        .item span:first-child { width: 56%; }
        .item span:nth-child(2) { width: 14%; }
        .item span:last-child { width: 30%; }
        .total-row { padding: 3px 0; color: #555; }
        .grand-total { color: #202020; font-size: 13px; font-weight: bold; }
        .change { color: #087a42; font-weight: bold; }
        .thanks { margin-top: 16px; text-align: center; line-height: 1.5; }
        .thanks span { color: #777; font-size: 9px; }
    </style>
</head>
<body>
    <h1>MJ'S SHAWARMA</h1>
    <div class="muted">Main Branch · Always Best</div>
    <div class="divider"></div>
    <div class="meta"><span><strong>RECEIPT #{{ ltrim((string) $order->order_number, '#') }}</strong></span><span>{{ $order->completed_at?->setTimezone('Asia/Manila')->format('Y-m-d H:i:s') ?? $order->submitted_at?->setTimezone('Asia/Manila')->format('Y-m-d H:i:s') }}</span></div>
    <div class="meta"><span>Customer order</span><span>{{ $payment->method === 'cod' ? 'CASH ON DELIVERY' : ($payment->method === 'gcash' ? 'GCASH' : strtoupper((string) $payment->method)) }}</span></div>
    <div class="divider"></div>
    <div class="meta items-header"><span>ITEM</span><span>QTY</span><span>AMOUNT</span></div>
    @foreach ($items as $item)
        <div class="item"><span>{{ $item->product_name_snapshot }}</span><span>{{ $item->quantity }}</span><span>PHP {{ $item->line_total_snapshot }}</span></div>
    @endforeach
    <div class="divider"></div>
    <div class="total-row"><span>Subtotal</span><span>PHP {{ $order->subtotal_snapshot }}</span></div>
    <div class="total-row"><span>Product discounts</span><span>- PHP {{ $order->product_discount_snapshot }}</span></div>
    <div class="total-row"><span>Delivery fee</span><span>PHP {{ $order->delivery_fee_snapshot }}</span></div>
    <div class="total-row"><span>Free-delivery discount</span><span>- PHP {{ $order->free_delivery_discount_snapshot }}</span></div>
    <div class="total-row grand-total"><span>TOTAL</span><span>PHP {{ $order->final_total_snapshot }}</span></div>
    @if ($payment->method === 'cash')
        <div class="total-row"><span>Cash received</span><span>PHP {{ $payment->cash_received }}</span></div>
        <div class="total-row change"><span>Change</span><span>PHP {{ $payment->change_amount }}</span></div>
    @endif
    <p class="thanks"><strong>Thank you for choosing MJ's!</strong><br><span>Always Best. See you again soon.</span></p>
</body>
</html>
