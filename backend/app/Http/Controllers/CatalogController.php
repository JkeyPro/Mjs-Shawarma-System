<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'category_id' => ['sometimes', 'integer', 'exists:product_categories,id'],
            'search' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:48'],
        ]);

        $products = Product::query()
            ->where('is_active', true)
            ->where('is_available', true)
            ->where(function ($query): void {
                $query->whereNull('category_id')
                    ->orWhereHas('category', fn ($category) => $category->where('is_active', true));
            })
            ->with('category:id,name')
            ->when(
                isset($filters['category_id']),
                fn ($query) => $query->where('category_id', $filters['category_id']),
            )
            ->when(isset($filters['search']), function ($query) use ($filters): void {
                $search = trim($filters['search']);
                if ($search === '') {
                    return;
                }

                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'ilike', '%'.$search.'%')
                        ->orWhere('description', 'ilike', '%'.$search.'%');
                });
            })
            ->orderBy('name')
            ->paginate($filters['per_page'] ?? 24)
            ->withQueryString();

        return response()->json(['products' => $products]);
    }

    public function categories(): JsonResponse
    {
        return response()->json([
            'categories' => Product::query()
                ->where('products.is_active', true)
                ->where('products.is_available', true)
                ->whereNotNull('products.category_id')
                ->join('product_categories', 'product_categories.id', '=', 'products.category_id')
                ->where('product_categories.is_active', true)
                ->select('product_categories.id', 'product_categories.name')
                ->distinct()
                ->orderBy('product_categories.name')
                ->get(),
        ]);
    }

    public function show(int $product): JsonResponse
    {
        $item = Product::query()
            ->whereKey($product)
            ->where('is_active', true)
            ->where('is_available', true)
            ->with('category:id,name')
            ->first();

        if (! $item) {
            abort(404, 'This product is not available.');
        }

        return response()->json(['product' => $item]);
    }
}
