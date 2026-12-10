<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class ManagerProductCatalogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->manager($request);

        return response()->json([
            'categories' => ProductCategory::query()
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            'ingredients' => Ingredient::query()
                ->orderBy('name')
                ->get(),
            'products' => Product::query()
                ->with(['category:id,name', 'ingredients:id,code,name,unit'])
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->manager($request);
        $data = $this->validateProduct($request);
        $imagePath = $this->storeImage($request);

        try {
            $product = DB::transaction(function () use ($data, $imagePath): Product {
                $product = Product::query()->create([
                    'sku' => strtoupper(trim($data['sku'])),
                    'name' => trim($data['name']),
                    'description' => $data['description'] ?? null,
                    'base_price' => $data['base_price'],
                    'category_id' => $data['category_id'] ?? null,
                    'image_path' => $imagePath,
                    'is_active' => $data['is_active'],
                    'is_available' => $data['is_available'],
                ]);
                $this->syncIngredients($product, $data['ingredients']);

                return $product;
            });
        } catch (Throwable $exception) {
            $this->deleteImage($imagePath);
            throw $exception;
        }

        return response()->json([
            'message' => 'Product created.',
            'product' => $this->loadProduct($product),
        ], 201);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $this->manager($request);
        $data = $this->validateProduct($request, $product);
        $newImagePath = $this->storeImage($request);
        $previousImagePath = $product->image_path;
        $removeImage = ($data['remove_image'] ?? false) && $newImagePath === null;

        try {
            $product = DB::transaction(function () use (
                $data,
                $newImagePath,
                $product,
                $removeImage
            ): Product {
                $product->update([
                    'sku' => strtoupper(trim($data['sku'])),
                    'name' => trim($data['name']),
                    'description' => $data['description'] ?? null,
                    'base_price' => $data['base_price'],
                    'category_id' => $data['category_id'] ?? null,
                    'image_path' => $newImagePath
                        ?? ($removeImage ? null : $product->image_path),
                    'is_active' => $data['is_active'],
                    'is_available' => $data['is_available'],
                ]);
                $this->syncIngredients($product, $data['ingredients']);

                return $product;
            });
        } catch (Throwable $exception) {
            $this->deleteImage($newImagePath);
            throw $exception;
        }

        if ($newImagePath !== null || $removeImage) {
            $this->deleteImage($previousImagePath);
        }

        return response()->json([
            'message' => 'Product updated.',
            'product' => $this->loadProduct($product),
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $this->manager($request);
        $request->merge(['name' => trim((string) $request->input('name', ''))]);
        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('product_categories', 'name'),
            ],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        $category = ProductCategory::query()->create([
            'name' => trim($data['name']),
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => true,
        ]);

        return response()->json([
            'message' => 'Product category created.',
            'category' => $category,
        ], 201);
    }

    public function storeIngredient(Request $request): JsonResponse
    {
        $this->manager($request);
        $request->merge([
            'code' => strtoupper(trim((string) $request->input('code', ''))),
            'name' => trim((string) $request->input('name', '')),
            'unit' => trim((string) $request->input('unit', '')),
        ]);
        $data = $request->validate([
            'code' => [
                'required',
                'string',
                'max:64',
                'regex:/\A[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\z/',
                Rule::unique('ingredients', 'code'),
            ],
            'name' => ['required', 'string', 'max:150'],
            'unit' => ['required', 'string', 'max:32'],
        ]);

        $ingredient = Ingredient::query()->create([
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'unit' => trim($data['unit']),
            'is_active' => true,
        ]);

        return response()->json([
            'message' => 'Ingredient created.',
            'ingredient' => $ingredient,
        ], 201);
    }

    private function validateProduct(Request $request, ?Product $product = null): array
    {
        $request->merge([
            'sku' => strtoupper(trim((string) $request->input('sku', ''))),
            'name' => trim((string) $request->input('name', '')),
        ]);

        return $request->validate([
            'sku' => [
                'required',
                'string',
                'max:64',
                'regex:/\A[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\z/',
                Rule::unique('products', 'sku')->ignore($product?->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'base_price' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'],
            'category_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')],
            'is_active' => ['required', 'boolean'],
            'is_available' => ['required', 'boolean'],
            'ingredients' => ['required', 'array', 'min:1'],
            'ingredients.*.ingredient_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('ingredients', 'id')->where('is_active', true),
            ],
            'ingredients.*.quantity_per_unit' => [
                'required',
                'regex:/\A\d{1,6}(?:\.\d{1,6})?\z/',
                'numeric',
                'gt:0',
            ],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_image' => ['sometimes', 'boolean'],
        ]);
    }

    private function syncIngredients(Product $product, array $ingredients): void
    {
        $product->ingredients()->sync(
            collect($ingredients)->mapWithKeys(
                fn (array $ingredient): array => [
                    $ingredient['ingredient_id'] => [
                        'quantity_per_unit' => $ingredient['quantity_per_unit'],
                    ],
                ],
            )->all(),
        );
    }

    private function storeImage(Request $request): ?string
    {
        $image = $request->file('image');
        if ($image === null) {
            return null;
        }

        $extension = $image->extension();
        if (! in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            abort(422, 'The product image must be a JPEG, PNG, or WebP image.');
        }

        $path = $image->storeAs(
            'products',
            Str::uuid().'.'.$extension,
            'public',
        );
        if (! is_string($path) || $path === '') {
            throw new \RuntimeException('The product image could not be stored.');
        }

        return $path;
    }

    private function loadProduct(Product $product): Product
    {
        return $product->load(['category:id,name', 'ingredients:id,code,name,unit']);
    }

    private function deleteImage(?string $path): void
    {
        if ($path === null || preg_match('/\Aproducts\/[0-9a-f-]{36}\.(?:jpg|jpeg|png|webp)\z/i', $path) !== 1) {
            return;
        }

        if (! Storage::disk('public')->delete($path)) {
            Log::warning('A managed product image could not be removed.', ['path' => $path]);
        }
    }

    private function manager(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee !== null
                && $employee->terminated_at === null
                && $employee->hasRole('manager'),
            403,
            'An active Manager account is required.',
        );

        return $employee;
    }
}
