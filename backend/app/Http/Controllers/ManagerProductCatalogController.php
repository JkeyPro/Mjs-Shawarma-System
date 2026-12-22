<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\QueryException;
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

    public function export(Request $request)
    {
        $this->manager($request);

        $products = Product::query()
            ->with(['category:id,name', 'ingredients:id,code'])
            ->orderBy('name')
            ->get();

        return response()->streamDownload(function () use ($products): void {
            $stream = fopen('php://output', 'wb');
            if ($stream === false) {
                throw new \RuntimeException('The product export stream could not be opened.');
            }

            fputcsv($stream, [
                'sku',
                'name',
                'description',
                'base_price',
                'category',
                'ingredient_codes',
                'is_active',
                'is_available',
            ], ',', '"', '');

            foreach ($products as $product) {
                fputcsv($stream, [
                    $product->sku,
                    $product->name,
                    $product->description,
                    $product->base_price,
                    $product->category?->name,
                    $product->ingredients->pluck('code')->implode(';'),
                    $product->is_active ? 'true' : 'false',
                    $product->is_available ? 'true' : 'false',
                ], ',', '"', '');
            }

            fclose($stream);
        }, 'products-import.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $this->manager($request);
        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
            'defer_ingredients' => ['sometimes', 'boolean'],
        ]);
        $deferIngredientsWasSpecified = $request->has('defer_ingredients');
        $deferIngredients = $request->boolean('defer_ingredients');

        $file = $request->file('file');
        $path = $file?->getRealPath();
        $result = [
            'rows_seen' => 0,
            'created' => 0,
            'updated' => 0,
            'drafted' => 0,
            'skipped' => 0,
            'issues' => [],
        ];

        if (! is_string($path) || ! is_readable($path)) {
            $result['issues'][] = ['row' => 0, 'message' => 'The uploaded file could not be read.'];

            return response()->json(['message' => 'The CSV was reviewed without changing the catalog.', 'import' => $result]);
        }

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            $result['issues'][] = ['row' => 0, 'message' => 'The uploaded file could not be opened.'];

            return response()->json(['message' => 'The CSV was reviewed without changing the catalog.', 'import' => $result]);
        }

        $firstLine = fgets($stream);
        $delimiter = is_string($firstLine) && substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        rewind($stream);
        $headers = fgetcsv($stream, 0, $delimiter, '"', '');

        if (! is_array($headers)) {
            fclose($stream);
            $result['issues'][] = ['row' => 1, 'message' => 'The CSV does not contain a header row.'];

            return response()->json(['message' => 'The CSV was reviewed without changing the catalog.', 'import' => $result]);
        }

        $headerMap = [];
        foreach ($headers as $index => $header) {
            $normalized = strtolower(trim((string) $header));
            $normalized = preg_replace('/^\xEF\xBB\xBF/', '', $normalized) ?? $normalized;
            $normalized = str_replace([' ', '-'], '_', $normalized);
            if ($normalized !== '' && ! array_key_exists($normalized, $headerMap)) {
                $headerMap[$normalized] = $index;
            }
        }

        if (! array_key_exists('base_price', $headerMap) && array_key_exists('price', $headerMap)) {
            $headerMap['base_price'] = $headerMap['price'];
        }
        if (! array_key_exists('is_available', $headerMap) && array_key_exists('available', $headerMap)) {
            $headerMap['is_available'] = $headerMap['available'];
        }

        $legacyFormat = array_key_exists('sku', $headerMap)
            || array_key_exists('ingredient_codes', $headerMap);
        $requiredHeaders = $legacyFormat
            ? ['sku', 'name', 'base_price', 'ingredient_codes']
            : ['name', 'category', 'base_price', 'description', 'is_available'];
        $missingHeaders = array_values(array_diff($requiredHeaders, array_keys($headerMap)));
        if ($missingHeaders !== []) {
            fclose($stream);
            $result['issues'][] = ['row' => 1, 'message' => 'Missing columns: '.implode(', ', $missingHeaders).'.'];

            return response()->json(['message' => 'The CSV was reviewed without changing the catalog.', 'import' => $result]);
        }

        $rowNumber = 1;
        $seenSkus = [];
        $deferIngredients = $deferIngredientsWasSpecified
            ? $deferIngredients
            : ! $legacyFormat;
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $rowNumber++;
            if (! is_array($row) || count(array_filter($row, fn (mixed $value): bool => trim((string) $value) !== '')) === 0) {
                continue;
            }

            $result['rows_seen']++;
            $record = [];
            foreach ($headerMap as $header => $index) {
                $record[$header] = trim((string) ($row[$index] ?? ''));
            }

            try {
                $importSku = $this->importSku($record);
                if (array_key_exists($importSku, $seenSkus)) {
                    throw new \RuntimeException('Duplicate product in CSV; the same SKU or generated product name was already listed on row '.$seenSkus[$importSku].'.');
                }
                $seenSkus[$importSku] = $rowNumber;
                $record['sku'] = $importSku;
                $record['_simple_format'] = ! $legacyFormat;

                $imported = DB::transaction(fn (): array => $this->importProductRow($record, $deferIngredients));
                $result[$imported['action']]++;
                if ($imported['draft_reason'] !== null && count($result['issues']) < 100) {
                    $result['issues'][] = [
                        'row' => $rowNumber,
                        'message' => 'Imported as an inactive draft. '.$imported['draft_reason'],
                    ];
                }
            } catch (Throwable $exception) {
                $result['skipped']++;
                if (count($result['issues']) < 100) {
                    $result['issues'][] = [
                        'row' => $rowNumber,
                        'message' => $exception instanceof \RuntimeException
                            ? $exception->getMessage()
                            : 'The row could not be imported.',
                    ];
                }
                if (! $exception instanceof \RuntimeException) {
                    report($exception);
                }
            }
        }

        fclose($stream);

        if ($result['rows_seen'] === 0 && $result['issues'] === []) {
            $result['issues'][] = [
                'row' => 0,
                'message' => 'No product data rows were found. Keep the header row, then add at least one CSV row with sku, name, base_price, and ingredient_codes values.',
            ];
        }

        return response()->json([
            'message' => 'CSV import completed. Invalid rows were skipped and listed for review.',
            'import' => $result,
        ]);
    }

    /** @return array{action:string,draft_reason:?string} */
    private function importProductRow(array $record, bool $deferIngredients = false): array
    {
        $sku = strtoupper(trim((string) ($record['sku'] ?? '')));
        $name = trim((string) ($record['name'] ?? ''));
        if ($sku === '' || preg_match('/\A[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\z/', $sku) !== 1) {
            throw new \RuntimeException('SKU is missing or invalid.');
        }
        if ($name === '' || mb_strlen($name) > 150) {
            throw new \RuntimeException('Product name is missing or too long.');
        }

        $price = $this->importPrice($record['base_price'] ?? '');
        $requestedActive = $this->importBoolean($record['is_active'] ?? '', true);
        $requestedAvailable = $this->importBoolean($record['is_available'] ?? '', true);
        $codes = array_values(array_unique(array_filter(array_map(
            fn (string $code): string => strtoupper(trim($code)),
            preg_split('/[;,|]+/', (string) ($record['ingredient_codes'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        ))));
        if ($codes === [] && ! $deferIngredients) {
            throw new \RuntimeException('At least one ingredient code is required.');
        }

        $ingredients = Ingredient::query()
            ->whereIn('code', $codes)
            ->where('is_active', true)
            ->get()
            ->keyBy('code');
        $missingIngredients = array_values(array_diff($codes, $ingredients->keys()->all()));
        if ($missingIngredients !== [] && ! $deferIngredients) {
            throw new \RuntimeException('Unknown or inactive ingredient codes: '.implode(', ', $missingIngredients).'.');
        }

        $categoryName = trim((string) ($record['category'] ?? ''));
        if (($record['_simple_format'] ?? false) && $categoryName === '') {
            throw new \RuntimeException('Category is required.');
        }
        if (($record['_simple_format'] ?? false) && trim((string) ($record['description'] ?? '')) === '') {
            throw new \RuntimeException('Description is required.');
        }
        $category = null;
        if ($categoryName !== '') {
            if (mb_strlen($categoryName) > 100 || preg_match('/\A[\pL\pN][\pL\pN &()\/\'-]{0,99}\z/u', $categoryName) !== 1) {
                throw new \RuntimeException('Category is missing or invalid.');
            }
            $category = ProductCategory::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($categoryName)])
                ->first();
            if ($category === null && ! $deferIngredients) {
                throw new \RuntimeException('Unknown category: '.$categoryName.'.');
            }
            if ($category === null) {
                $category = ProductCategory::query()->create([
                    'name' => $categoryName,
                    'sort_order' => ((int) (ProductCategory::query()->max('sort_order') ?? -1)) + 1,
                    'is_active' => true,
                ]);
            }
        }

        $product = Product::query()->where('sku', $sku)->first();
        $action = $product === null ? 'created' : 'updated';
        $product ??= new Product;
        $isDraft = $codes === [] || $missingIngredients !== [];
        $product->fill([
            'sku' => $sku,
            'name' => $name,
            'description' => trim((string) ($record['description'] ?? '')) ?: null,
            'base_price' => $price,
            'category_id' => $category?->id,
            'is_active' => ! $isDraft
                ? $requestedActive
                : false,
            'is_available' => ! $isDraft
                ? $requestedAvailable
                : false,
        ]);
        $product->save();

        if ($missingIngredients === []) {
            if ($codes !== []) {
                $product->ingredients()->sync(collect($codes)->mapWithKeys(
                    fn (string $code): array => [$ingredients[$code]->id => ['quantity_per_unit' => '1.000000']],
                )->all());
            }
        }

        return [
            'action' => $isDraft ? 'drafted' : $action,
            'draft_reason' => $isDraft
                ? ($missingIngredients === []
                    ? 'Add active ingredients before activating.'
                    : 'Add active ingredients before activating: '.implode(', ', $missingIngredients).'.')
                : null,
        ];
    }

    private function importSku(array $record): string
    {
        $providedSku = trim((string) ($record['sku'] ?? ''));
        if ($providedSku !== '') {
            if (preg_match('/\A[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\z/', $providedSku) !== 1) {
                throw new \RuntimeException('SKU is missing or invalid.');
            }

            return strtoupper($providedSku);
        }

        $name = trim((string) ($record['name'] ?? ''));
        $generated = strtoupper(Str::slug($name, '-'));
        if ($generated === '') {
            throw new \RuntimeException('Product name is missing or invalid.');
        }

        return substr('IMPORT-'.$generated, 0, 64);
    }

    private function importPrice(string $value): string
    {
        $value = trim(str_replace(['₱', 'PHP', 'php'], '', $value));
        if (str_contains($value, ',') && ! str_contains($value, '.')) {
            $value = str_replace(',', '.', $value);
        } else {
            $value = str_replace(',', '', $value);
        }
        $value = preg_replace('/[^0-9.]/', '', $value) ?? '';
        if (! preg_match('/\A\d+(?:\.\d{1,2})?\z/', $value) || (float) $value <= 0 || (float) $value > 9999999999.99) {
            throw new \RuntimeException('Price is missing or invalid.');
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function importBoolean(string $value, bool $default): bool
    {
        $normalized = strtolower(trim($value));
        if ($normalized === '') {
            return $default;
        }
        if (in_array($normalized, ['1', 'true', 'yes', 'y', 'active', 'available'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'n', 'inactive', 'unavailable'], true)) {
            return false;
        }

        throw new \RuntimeException('Boolean value is invalid. Use true/false, yes/no, or 1/0.');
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

    public function destroy(Request $request, Product $product): JsonResponse
    {
        $this->manager($request);
        $imagePath = $product->image_path;

        try {
            DB::transaction(function () use ($product): void {
                $lockedProduct = Product::query()
                    ->whereKey($product->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $references = [
                    'order history' => DB::table('order_items')
                        ->where('product_id', $lockedProduct->getKey())
                        ->exists(),
                    'customer carts' => DB::table('cart_items')
                        ->where('product_id', $lockedProduct->getKey())
                        ->exists(),
                    'promotions' => DB::table('promotion_products')
                        ->where('product_id', $lockedProduct->getKey())
                        ->exists(),
                ];
                $blockedBy = array_keys(array_filter($references));

                if ($blockedBy !== []) {
                    abort(response()->json([
                        'message' => 'This product cannot be permanently deleted because it is referenced by '.implode(', ', $blockedBy).'. Deactivate it instead.',
                        'references' => $blockedBy,
                    ], 409));
                }

                // Recipe rows are safe to remove only after all protected
                // business references have been checked.
                $lockedProduct->ingredients()->detach();
                $lockedProduct->delete();
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) !== '23503') {
                throw $exception;
            }

            return response()->json([
                'message' => 'This product could not be deleted because it was referenced by another record. Deactivate it instead.',
            ], 409);
        }

        $this->deleteImage($imagePath);

        return response()->json([
            'message' => 'Product permanently deleted.',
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
        ]);

        $category = DB::transaction(function () use ($data): ProductCategory {
            $highestSortOrder = ProductCategory::query()->max('sort_order');
            $nextSortOrder = $highestSortOrder === null ? 0 : ((int) $highestSortOrder) + 1;

            return ProductCategory::query()->create([
                'name' => trim($data['name']),
                'sort_order' => $nextSortOrder,
                'is_active' => true,
            ]);
        });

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
            config('filesystems.product_uploads_disk', 'public'),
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

        if (! Storage::disk(config('filesystems.product_uploads_disk', 'public'))->delete($path)) {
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
