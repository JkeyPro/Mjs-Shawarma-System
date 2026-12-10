<?php

namespace App\Http\Controllers;

use App\Models\CartItem;
use App\Models\CustomerProfile;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CartController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $profile = $this->customerProfile($request);
        $cart = $profile->cart()->with('items.product')->firstOrCreate([
            'customer_profile_id' => $profile->id,
        ]);
        $subtotalCents = $cart->items->sum(fn (CartItem $item): int => $this->moneyToCents((string) $item->product->base_price) * (int) $item->quantity
        );

        return response()->json([
            'cart' => $cart,
            'summary' => [
                'item_count' => $cart->items->sum('quantity'),
                'food_subtotal' => number_format($subtotalCents / 100, 2, '.', ''),
            ],
        ]);
    }

    public function storeItem(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $profile = $this->customerProfile($request);
        [$item, $wasCreated] = DB::transaction(function () use ($profile, $validated): array {
            $cart = $profile->cart()->firstOrCreate([
                'customer_profile_id' => $profile->id,
            ]);
            DB::table('carts')->where('id', $cart->id)->lockForUpdate()->first();

            $product = Product::query()
                ->whereKey($validated['product_id'])
                ->where('is_active', true)
                ->where('is_available', true)
                ->lockForUpdate()
                ->first();
            if (! $product) {
                abort(422, 'Product is not available.');
            }

            $item = CartItem::query()
                ->where('cart_id', $cart->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if ($item) {
                $item->quantity += $validated['quantity'];
                $item->save();

                return [$item, false];
            }

            return [CartItem::create([
                'cart_id' => $cart->id,
                'product_id' => $product->id,
                'quantity' => $validated['quantity'],
            ]), true];
        });

        return response()->json([
            'item' => $item->load('product'),
        ], $wasCreated ? 201 : 200);
    }

    public function updateItem(Request $request, CartItem $cartItem): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $profile = $this->customerProfile($request);
        $ownsItem = $cartItem->cart()
            ->where('customer_profile_id', $profile->id)
            ->exists();

        if (! $ownsItem) {
            return response()->json([
                'message' => 'You cannot modify this cart item.',
            ], 403);
        }

        $cartItem->quantity = $validated['quantity'];
        $cartItem->save();

        return response()->json([
            'item' => $cartItem->load('product'),
        ]);
    }

    public function destroyItem(Request $request, CartItem $cartItem): JsonResponse
    {
        $profile = $this->customerProfile($request);
        $ownsItem = $cartItem->cart()
            ->where('customer_profile_id', $profile->id)
            ->exists();

        if (! $ownsItem) {
            return response()->json([
                'message' => 'You cannot modify this cart item.',
            ], 403);
        }

        $cartItem->delete();

        return response()->json([
            'deleted' => true,
        ]);
    }

    private function customerProfile(Request $request): CustomerProfile
    {
        $profile = $request->user()?->customerProfile;

        abort_unless($profile, 403, 'Customer profile is required.');

        return $profile;
    }

    private function moneyToCents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
