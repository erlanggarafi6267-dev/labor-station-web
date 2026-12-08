<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductManagementAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createRole(string $slug): Role
    {
        return Role::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
        ]);
    }

    private function createUser(
        string $roleSlug,
        string $email
    ): User {
        $role = $this->createRole($roleSlug);

        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function grantPermission(
        User $user,
        string $slug
    ): void {
        $permission = Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => ucfirst(str_replace('.', ' ', $slug))]
        );

        $user->permissions()->attach($permission->id);
    }

    private function createProduct(): Product
    {
        $category = Category::create([
            'name' => 'Minuman',
            'slug' => 'minuman',
            'description' => 'Kategori minuman',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Es Teh',
            'slug' => 'es-teh',
            'sku' => 'TEST-001',
            'description' => 'Produk untuk pengujian',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'AVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 5000,
            'is_active' => true,
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'GRABFOOD',
            'price' => 7000,
            'is_active' => true,
        ]);

        return $product;
    }

    public function test_controller_denies_product_update_before_payload_validation_without_permissions(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-product-validation-probe@example.com'
        );
        $product = $this->createProduct();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", [
                'name' => '',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Es Teh',
        ]);
    }

    public function test_product_update_uses_persisted_permission_not_stale_authenticated_relation(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-product-stale-permission@example.com'
        );
        $this->grantPermission($user, 'product.update');
        $product = $this->createProduct();

        // Prime the authenticated model's relation before revoking in storage.
        $this->actingAs($user, 'sanctum');
        $this->assertTrue(auth('sanctum')->user()->hasPermission('product.update'));

        $user->permissions()->detach();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->putJson("/api/owner/products/{$product->id}", [
                'name' => 'Nama Tidak Boleh Berubah',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Es Teh',
        ]);
    }

    public function test_staff_with_status_permission_can_update_product_status(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-status@example.com'
        );

        $this->grantPermission(
            $user,
            'product.status.update'
        );

        $product = $this->createProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", [
                'offline_status' => 'UNAVAILABLE',
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'offline_status' => 'UNAVAILABLE',
        ]);

        $this->assertDatabaseHas('product_prices', [
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'is_active' => false,
        ]);
    }

    public function test_staff_without_status_permission_cannot_update_product_status(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-no-status@example.com'
        );

        $product = $this->createProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", [
                'offline_status' => 'UNAVAILABLE',
            ]);

        $response->assertForbidden()
            ->assertJsonPath(
                'required_permission',
                'product.status.update'
            );

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'offline_status' => 'AVAILABLE',
        ]);
    }

    public function test_staff_with_product_update_permission_can_update_product_name(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-update@example.com'
        );

        $this->grantPermission(
            $user,
            'product.update'
        );

        $product = $this->createProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", [
                'name' => 'Es Teh Manis',
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Es Teh Manis',
        ]);
    }

    public function test_staff_without_product_update_permission_cannot_update_product_name(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-no-update@example.com'
        );

        $product = $this->createProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", [
                'name' => 'Nama Tidak Sah',
            ]);

        $response->assertForbidden()
            ->assertJsonPath(
                'required_permission',
                'product.update'
            );

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Es Teh',
        ]);
    }

    public function test_empty_update_request_is_rejected(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-empty@example.com'
        );

        $product = $this->createProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", []);

        $response->assertUnprocessable();

        $this->assertDatabaseMissing('audit_logs', [
            'entity_type' => 'PRODUCT',
            'entity_id' => $product->id,
            'action' => 'UPDATE_PRODUCT',
        ]);
    }

    public function test_unknown_update_field_is_rejected(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-unknown@example.com'
        );

        $product = $this->createProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", [
                'is_owner' => true,
            ]);

        $response->assertUnprocessable();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Es Teh',
        ]);
    }

    public function test_guest_cannot_update_product(): void
    {
        $product = $this->createProduct();

        $response = $this->putJson(
            "/api/owner/products/{$product->id}",
            [
                'name' => 'Perubahan Tanpa Login',
            ]
        );

        $response->assertUnauthorized();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Es Teh',
        ]);
    }

    public function test_staff_with_status_permission_can_restore_archived_product(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-restore@example.com'
        );

        $this->grantPermission(
            $user,
            'product.status.update'
        );

        $product = $this->createProduct();

        $product->update([
            'is_active' => false,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        $product->prices()->update([
            'is_active' => false,
        ]);

        $product->delete();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", [
                'is_active' => true,
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'is_active' => true,
            'deleted_at' => null,
        ]);

        $this->assertDatabaseHas('product_prices', [
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 5000,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('product_prices', [
            'product_id' => $product->id,
            'sales_channel' => 'GRABFOOD',
            'price' => 7000,
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'PRODUCT',
            'entity_id' => $product->id,
            'action' => 'RESTORE_PRODUCT',
        ]);
    }


public function test_deactivating_product_deactivates_all_channel_prices(): void
{
    $user = $this->createUser(
        'staff',
        'staff-deactivate-product@example.com'
    );

    $this->grantPermission($user, 'product.status.update');

    $product = $this->createProduct();

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/owner/products/{$product->id}", [
            'is_active' => false,
        ]);

    $response->assertOk();

    $this->assertDatabaseHas('products', [
        'id' => $product->id,
        'is_active' => false,
    ]);

    $this->assertDatabaseHas('product_prices', [
        'product_id' => $product->id,
        'sales_channel' => 'OFFLINE',
        'is_active' => false,
    ]);

    $this->assertDatabaseHas('product_prices', [
        'product_id' => $product->id,
        'sales_channel' => 'GRABFOOD',
        'is_active' => false,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'entity_type' => 'PRODUCT',
        'entity_id' => $product->id,
        'action' => 'UPDATE_PRODUCT',
    ]);

    }

public function test_reactivating_product_synchronizes_channel_prices(): void
{
    $user = $this->createUser(
        'staff',
        'staff-reactivate-product@example.com'
    );

    $this->grantPermission($user, 'product.status.update');

    $product = $this->createProduct();

    $product->update([
        'is_active' => false,
        'offline_status' => 'AVAILABLE',
        'grabfood_status' => 'UNAVAILABLE',
    ]);

    $product->prices()->update([
        'is_active' => false,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/owner/products/{$product->id}", [
            'is_active' => true,
        ]);

    $response->assertOk();

    $this->assertDatabaseHas('products', [
        'id' => $product->id,
        'is_active' => true,
        'offline_status' => 'AVAILABLE',
        'grabfood_status' => 'UNAVAILABLE',
    ]);

    $this->assertDatabaseHas('product_prices', [
        'product_id' => $product->id,
        'sales_channel' => 'OFFLINE',
        'price' => 5000,
        'is_active' => true,
    ]);

    $this->assertDatabaseHas('product_prices', [
        'product_id' => $product->id,
        'sales_channel' => 'GRABFOOD',
        'price' => 7000,
        'is_active' => false,
    ]);
}

public function test_product_price_above_postgresql_bigint_limit_is_rejected(): void
{
    $user = $this->createUser(
        'staff',
        'staff-bigint-price@example.com'
    );

    $this->grantPermission($user, 'product.price.update');

    $product = $this->createProduct();

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/owner/products/{$product->id}", [
            'prices' => [
                [
                    'sales_channel' => 'OFFLINE',
                    'price' => '9223372036854775808',
                ],
            ],
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors('prices.0.price');

    $this->assertDatabaseHas('product_prices', [
        'product_id' => $product->id,
        'sales_channel' => 'OFFLINE',
        'price' => 5000,
        'is_active' => true,
    ]);
}

public function test_updating_channel_status_preserves_other_channel_price(): void
{
    $user = $this->createUser(
        'staff',
        'staff-channel-status@example.com'
    );

    $this->grantPermission($user, 'product.status.update');

    $product = $this->createProduct();

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/owner/products/{$product->id}", [
            'grabfood_status' => 'UNAVAILABLE',
        ]);

    $response->assertOk();

    $this->assertDatabaseHas('product_prices', [
        'product_id' => $product->id,
        'sales_channel' => 'OFFLINE',
        'price' => 5000,
        'is_active' => true,
    ]);

    $this->assertDatabaseHas('product_prices', [
        'product_id' => $product->id,
        'sales_channel' => 'GRABFOOD',
        'price' => 7000,
        'is_active' => false,
    ]);
}


    public function test_controller_denies_product_create_before_validation_without_permission(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-create-validation-probe@example.com'
        );
        $category = $this->createProduct()->category;

        $response = $this
            ->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->postJson('/api/owner/products', [
                'category_id' => 999999,
                'name' => '',
                'sku' => 'INVALID-PROBE',
                'offline_status' => 'INVALID',
                'grabfood_status' => 'AVAILABLE',
                'prices' => [],
            ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('products', [
            'sku' => 'INVALID-PROBE',
        ]);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_staff_without_create_permission_cannot_create_product(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-no-create@example.com'
        );

        $category = $this->createProduct()->category;

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/owner/products', [
                'category_id' => $category->id,
                'name' => 'Produk Tanpa Izin',
                'sku' => 'TEST-NO-CREATE',
                'offline_status' => 'AVAILABLE',
                'grabfood_status' => 'AVAILABLE',
                'prices' => [
                    ['sales_channel' => 'OFFLINE', 'price' => 5000],
                    ['sales_channel' => 'GRABFOOD', 'price' => 7000],
                ],
            ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('products', [
            'sku' => 'TEST-NO-CREATE',
        ]);
    }

    public function test_staff_with_create_permission_can_create_product(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-create@example.com'
        );

        $this->grantPermission($user, 'product.create');
        $category = $this->createProduct()->category;

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/owner/products', [
                'category_id' => $category->id,
                'name' => 'Produk Berizin',
                'sku' => 'TEST-CREATE-OK',
                'offline_status' => 'AVAILABLE',
                'grabfood_status' => 'AVAILABLE',
                'prices' => [
                    ['sales_channel' => 'OFFLINE', 'price' => 5000],
                    ['sales_channel' => 'GRABFOOD', 'price' => 7000],
                ],
            ]);

        $response->assertCreated();

        $this->assertDatabaseHas('products', [
            'sku' => 'TEST-CREATE-OK',
            'name' => 'Produk Berizin',
        ]);
    }

    public function test_staff_without_delete_permission_cannot_archive_product(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-no-delete@example.com'
        );

        $product = $this->createProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/owner/products/{$product->id}");

        $response->assertForbidden();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'deleted_at' => null,
        ]);
    }

    public function test_staff_with_delete_permission_can_archive_product(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-delete@example.com'
        );

        $this->grantPermission($user, 'product.delete');
        $product = $this->createProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/owner/products/{$product->id}");

        $response->assertOk();

        $this->assertSoftDeleted('products', [
            'id' => $product->id,
        ]);

        $this->assertDatabaseHas('product_prices', [
            'product_id' => $product->id,
            'is_active' => false,
        ]);
    }


    public function test_product_create_rejects_external_and_traversal_image_paths(): void
    {
        $user = $this->createUser('staff', 'staff-image-create@example.com');
        $this->grantPermission($user, 'product.create');
        $category = $this->createProduct()->category;

        foreach ([
            'https://attacker.example/payload.svg',
            '//attacker.example/payload.svg',
            '../../private/secret.png',
            'products/%2e%2e/private.png',
            'C:/private/secret.png',
        ] as $index => $imagePath) {
            $response = $this->actingAs($user, 'sanctum')
                ->postJson('/api/owner/products', [
                    'category_id' => $category->id,
                    'name' => 'Invalid Image Product '.$index,
                    'sku' => 'INVALID-IMAGE-'.$index,
                    'image_path' => $imagePath,
                    'offline_status' => 'AVAILABLE',
                    'grabfood_status' => 'UNAVAILABLE',
                    'prices' => [
                        ['sales_channel' => 'OFFLINE', 'price' => 5000],
                    ],
                ]);

            $response->assertUnprocessable()
                ->assertJsonValidationErrors('image_path');
        }

        $this->assertDatabaseMissing('products', [
            'sku' => 'INVALID-IMAGE-0',
        ]);
    }

    public function test_product_create_accepts_relative_storage_image_key(): void
    {
        $user = $this->createUser('staff', 'staff-image-valid@example.com');
        $this->grantPermission($user, 'product.create');
        $category = $this->createProduct()->category;

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/owner/products', [
                'category_id' => $category->id,
                'name' => 'Product Image Key',
                'sku' => 'VALID-IMAGE-KEY',
                'image_path' => 'products/es-teh.webp',
                'offline_status' => 'AVAILABLE',
                'grabfood_status' => 'UNAVAILABLE',
                'prices' => [
                    ['sales_channel' => 'OFFLINE', 'price' => 5000],
                ],
            ]);

        $response->assertCreated();

        $this->assertDatabaseHas('products', [
            'sku' => 'VALID-IMAGE-KEY',
            'image_path' => 'products/es-teh.webp',
        ]);
    }

    public function test_product_update_rejects_image_path_traversal(): void
    {
        $user = $this->createUser('staff', 'staff-image-update@example.com');
        $this->grantPermission($user, 'product.update');
        $product = $this->createProduct();

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", [
                'image_path' => '../private/secret.png',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image_path');

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'image_path' => null,
        ]);
    }



    public function test_product_description_is_bounded_on_update(): void
    {
        $user = $this->createUser(
            'staff',
            'staff-long-description@example.com'
        );

        $this->grantPermission($user, 'product.update');
        $product = $this->createProduct();

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/owner/products/{$product->id}", [
                'description' => str_repeat('A', 5001),
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['description']);

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'description' => 'Produk untuk pengujian',
        ]);
    }



    public function test_product_catalog_and_management_reads_recheck_view_permission_when_middleware_is_bypassed(): void
    {
        $staff = $this->createUser(
            'staff',
            'product-read-bypass@example.com'
        );
        $product = $this->createProduct();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/products?sales_channel=OFFLINE')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/products')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson("/api/owner/products/{$product->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Es Teh',
        ]);
    }


}

