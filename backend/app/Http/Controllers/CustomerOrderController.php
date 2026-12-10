<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $profile = $request->user()?->customerProfile;
        abort_unless($profile, 403, 'Customer profile is required.');

        return response()->json([
            'orders' => Order::query()
                ->where('customer_profile_id', $profile->id)
                ->with([
                    'items',
                    'deliveryAddressSnapshot',
                    'payment.attempts:id,payment_id,order_id,method,status,submitted_amount,gcash_reference,submitted_at,rejection_reason',
                    'statusHistory',
                ])
                ->orderByDesc('submitted_at')
                ->paginate(20),
        ]);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $profile = $request->user()?->customerProfile;
        abort_unless($profile && (int) $order->customer_profile_id === (int) $profile->id, 404);

        return response()->json([
            'order' => $order->load([
                'items',
                'deliveryAddressSnapshot',
                'payment.attempts:id,payment_id,order_id,method,status,submitted_amount,gcash_reference,submitted_at,rejection_reason',
                'statusHistory',
                'deliveryAttempts.contractorAssignment',
            ]),
        ]);
    }

    public function reorder(Request $request, Order $order): JsonResponse
    {
        $profile = $request->user()?->customerProfile;
        abort_unless($profile && (int) $order->customer_profile_id === (int) $profile->id, 404);

        $sourceItems = $order->items()->orderBy('product_id')->get();
        if ($sourceItems->isEmpty()) {
            throw ValidationException::withMessages([
                'order' => 'This order has no items to reorder.',
            ]);
        }

        $cart = DB::transaction(function () use ($profile, $sourceItems) {
            $cart = DB::table('carts')
                ->where('customer_profile_id', $profile->id)
                ->lockForUpdate()
                ->first();

            if (! $cart) {
                $cartId = DB::table('carts')->insertGetId([
                    'customer_profile_id' => $profile->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $cart = (object) ['id' => $cartId];
            }

            $products = DB::table('products')
                ->whereIn('id', $sourceItems->pluck('product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            foreach ($sourceItems as $item) {
                $product = $products->get($item->product_id);
                if (! $product || ! $product->is_active || ! $product->is_available) {
                    throw ValidationException::withMessages([
                        'order' => 'One or more products from this order are no longer available.',
                    ]);
                }
            }

            $existingItems = DB::table('cart_items')
                ->where('cart_id', $cart->id)
                ->whereIn('product_id', $sourceItems->pluck('product_id'))
                ->orderBy('product_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('product_id');

            foreach ($sourceItems as $item) {
                $existing = $existingItems->get($item->product_id);
                $quantity = (int) $item->quantity + (int) ($existing->quantity ?? 0);

                if ($existing) {
                    DB::table('cart_items')->where('id', $existing->id)->update([
                        'quantity' => $quantity,
                        'updated_at' => now(),
                    ]);
                    $existingItems->put($item->product_id, (object) [
                        'id' => $existing->id,
                        'quantity' => $quantity,
                    ]);
                } else {
                    $itemId = DB::table('cart_items')->insertGetId([
                        'cart_id' => $cart->id,
                        'product_id' => $item->product_id,
                        'quantity' => $quantity,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $existingItems->put($item->product_id, (object) [
                        'id' => $itemId,
                        'quantity' => $quantity,
                    ]);
                }
            }

            return $cart;
        });

        return response()->json([
            'message' => 'Available products were added to your cart at their current prices.',
            'cart_id' => $cart->id,
        ]);
    }
}
