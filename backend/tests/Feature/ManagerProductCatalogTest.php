<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class ManagerProductCatalogTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']);
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Storage::disk('public')->deleteDirectory('products');
        parent::tearDown();
    }

    public function test_manager_can_create_a_category_ingredient_and_image_product_for_the_shared_catalog(): void
    {
        [$manager] = $this->createEmployee('manager');

        $category = $this->actingAs($manager)
            ->postJson('/api/manager/product-categories', [
                'name' => 'Test wraps '.strtoupper(bin2hex(random_bytes(3))),
                'sort_order' => 1,
            ])
            ->assertCreated()
            ->json('category');

        $ingredient = $this->postJson('/api/manager/ingredients', [
            'code' => 'CHICKEN-'.strtoupper(bin2hex(random_bytes(3))),
            'name' => 'Chicken',
            'unit' => 'g',
        ])
            ->assertCreated()
            ->json('ingredient');

        $response = $this->post('/api/manager/products', [
            'sku' => 'TEST-WRAP-'.strtoupper(bin2hex(random_bytes(3))),
            'name' => 'Test chicken wrap',
            'description' => 'A test product.',
            'base_price' => '149.00',
            'category_id' => (string) $category['id'],
            'is_active' => '1',
            'is_available' => '1',
            'ingredients' => [[
                'ingredient_id' => (string) $ingredient['id'],
                'quantity_per_unit' => '0.250000',
            ]],
            'image' => UploadedFile::fake()->create('wrap.jpg', 10, 'image/jpeg'),
        ], ['Accept' => 'application/json'])
            ->assertCreated();

        $product = $response->json('product');
        $this->assertSame('products/'.$this->filenameFromPath($product['image_path']), $product['image_path']);
        $this->assertSame('0.250000', $product['ingredients'][0]['pivot']['quantity_per_unit']);
        Storage::disk('public')->assertExists($product['image_path']);

        $this->getJson('/api/manager/products')
            ->assertOk()
            ->assertJsonFragment(['id' => $product['id'], 'name' => 'Test chicken wrap']);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonFragment(['id' => $product['id'], 'name' => 'Test chicken wrap']);

        $this->get('/api/products/images/'.$this->filenameFromPath($product['image_path']))
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg');
        $this->get('/api/products/images/not-a-valid-image.jpg')->assertNotFound();

        $this->post('/api/manager/products/'.$product['id'], [
            '_method' => 'PUT',
            'sku' => $product['sku'],
            'name' => 'Test chicken wrap',
            'description' => 'A test product.',
            'base_price' => '149.00',
            'category_id' => (string) $category['id'],
            'is_active' => '1',
            'is_available' => '0',
            'ingredients' => [[
                'ingredient_id' => (string) $ingredient['id'],
                'quantity_per_unit' => '0.250000',
            ]],
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('product.is_available', false);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonMissing(['id' => $product['id'], 'name' => 'Test chicken wrap']);
    }

    public function test_non_manager_cannot_manage_the_product_catalog(): void
    {
        [$cashier] = $this->createEmployee('cashier');

        $this->actingAs($cashier)
            ->getJson('/api/manager/products')
            ->assertForbidden();

        $this->postJson('/api/manager/ingredients', [
            'code' => 'NOT-ALLOWED',
            'name' => 'Unauthorized ingredient',
            'unit' => 'g',
        ])->assertForbidden();
    }

    private function filenameFromPath(string $path): string
    {
        return basename($path);
    }

    private function createEmployee(string $roleName): array
    {
        $now = now();
        $suffix = strtolower(bin2hex(random_bytes(5)));
        $userId = DB::table('users')->insertGetId([
            'name' => ucfirst($roleName).' Product Test',
            'email' => $roleName.'-product-'.$suffix.'@example.test',
            'password' => Hash::make('temporary-password'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => strtoupper($roleName).'-'.strtoupper(bin2hex(random_bytes(4))),
            'full_name' => ucfirst($roleName).' Product Test',
            'hired_at' => $now,
            'terminated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('employee_roles')->insert([
            'employee_id' => $employeeId,
            'role_id' => DB::table('roles')->where('name', $roleName)->value('id'),
        ]);

        return [User::query()->findOrFail($userId), $employeeId];
    }
}
