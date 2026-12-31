<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductGranularAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createStaffWithPermissions(array $slugs): User
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Product Test Staff',
            'email' => 'product-staff@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);

        foreach ($slugs as $slug) {
            $permission = Permission::create([
                'name' => $slug,
                'slug' => $slug,
            ]);

            $user->permissions()->attach($permission->id, [
                'granted_by' => $user->id,
            ]);
        }

        Sanctum::actingAs($user);

        return $user;
    }

    private function createProduct(): Product
    {
        $category = Category::create([
            'name' => 'Coffee',
            'slug' => 'coffee',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Americano',
            'slug' => 'americano',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 18000,
            'is_active' => true,
        ]);

        return $product;
    }

    public function test_price_only_permission_can_update_price_without_general_product_permission(): void
    {
        $this->createStaffWithPermissions(['product.price.update']);
        $product = $this->createProduct();

        $this->putJson("/api/owner/products/{$product->id}", [
            'prices' => [
                [
                    'sales_channel' => 'OFFLINE',
                    'price' => 20000,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonMissingPath('data.name')
            ->assertJsonMissingPath('data.category')
            ->assertJsonMissingPath('data.prices');

        $this->assertDatabaseHas('product_prices', [
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 20000,
            'is_active' => true,
        ]);
    }

    public function test_price_update_is_forbidden_without_price_permission(): void
    {
        $this->createStaffWithPermissions([]);
        $product = $this->createProduct();

        $this->putJson("/api/owner/products/{$product->id}", [
            'prices' => [
                [
                    'sales_channel' => 'OFFLINE',
                    'price' => 20000,
                ],
            ],
        ])->assertForbidden();

        $this->assertDatabaseHas('product_prices', [
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 18000,
        ]);
    }

    public function test_general_product_permission_does_not_grant_price_update_permission(): void
    {
        $this->createStaffWithPermissions(['product.update']);
        $product = $this->createProduct();

        $this->putJson("/api/owner/products/{$product->id}", [
            'prices' => [
                [
                    'sales_channel' => 'OFFLINE',
                    'price' => 20000,
                ],
            ],
        ])->assertForbidden();

        $this->assertDatabaseHas('product_prices', [
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 18000,
        ]);
    }


    public function test_unauthorized_update_does_not_reveal_whether_product_exists(): void
    {
        $this->createStaffWithPermissions([]);

        $this->putJson('/api/owner/products/999999', [
            'name' => 'Unauthorized probe',
        ])->assertForbidden();
    }

    public function test_stale_owner_role_cache_cannot_authorize_product_write_after_role_downgrade(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);
        $staffRole = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Stale Role Owner',
            'email' => 'stale-role-owner@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $ownerRole->id,
        ]);

        // Keep the Owner relationship cached on the authenticated object.
        $user->load('role');

        $category = Category::create([
            'name' => 'Role Boundary Coffee',
            'slug' => 'role-boundary-coffee',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Protected Product',
            'slug' => 'protected-product',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);
        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 18000,
            'is_active' => true,
        ]);

        // Simulate a role downgrade made by another committed database write.
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $user->id)
            ->update(['role_id' => $staffRole->id]);

        Sanctum::actingAs($user);

        $this->putJson("/api/owner/products/{$product->id}", [
            'name' => 'Unauthorized Rename',
        ])->assertForbidden();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Protected Product',
        ]);

        // A stale Owner role must not turn a missing-resource probe into 404.
        $this->putJson('/api/owner/products/999999', [
            'name' => 'Unauthorized Existence Probe',
        ])->assertForbidden();
    }


    public function test_product_names_without_slug_characters_receive_a_unique_fallback_slug(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Product Slug Owner',
            'email' => 'product-slug-owner@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $ownerRole->id,
        ]);

        $category = Category::create([
            'name' => 'Slug Fallback Category',
            'slug' => 'slug-fallback-category',
            'is_active' => true,
        ]);

        Sanctum::actingAs($owner);

        $payload = [
            'category_id' => $category->id,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
            'prices' => [
                [
                    'sales_channel' => 'OFFLINE',
                    'price' => 18000,
                ],
            ],
        ];

        $this->postJson('/api/owner/products', [
            ...$payload,
            'name' => '!!!',
        ])->assertCreated()
            ->assertJsonPath('data.slug', 'produk');

        $this->postJson('/api/owner/products', [
            ...$payload,
            'name' => '???',
        ])->assertCreated()
            ->assertJsonPath('data.slug', 'produk-1');

        $this->assertDatabaseHas('products', [
            'name' => '!!!',
            'slug' => 'produk',
        ]);
        $this->assertDatabaseHas('products', [
            'name' => '???',
            'slug' => 'produk-1',
        ]);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_product_creation_rejects_description_above_server_limit(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Product Description Owner',
            'email' => 'product-description-create@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $ownerRole->id,
        ]);

        $category = Category::create([
            'name' => 'Bounded Description Category',
            'slug' => 'bounded-description-category',
            'is_active' => true,
        ]);

        Sanctum::actingAs($owner);

        $this->postJson('/api/owner/products', [
            'category_id' => $category->id,
            'name' => 'Bounded Description Product',
            'description' => str_repeat('d', 5001),
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
            'prices' => [
                [
                    'sales_channel' => 'OFFLINE',
                    'price' => 18000,
                ],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('description');

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_prices', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'CREATE_PRODUCT',
        ]);
    }

    public function test_product_update_rejects_description_above_server_limit_without_mutation(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Product Description Update Owner',
            'email' => 'product-description-update@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $ownerRole->id,
        ]);

        $product = $this->createProduct();

        Sanctum::actingAs($owner);

        $this->putJson("/api/owner/products/{$product->id}", [
            'description' => str_repeat('d', 5001),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('description');

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'description' => null,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_PRODUCT',
            'entity_id' => $product->id,
        ]);
    }


    public function test_product_creation_rejects_more_temperature_options_than_supported(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Temperature Bounds Owner',
            'email' => 'temperature-bounds-create@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $ownerRole->id,
        ]);

        $category = Category::create([
            'name' => 'Temperature Bounds Category',
            'slug' => 'temperature-bounds-category',
            'is_active' => true,
        ]);

        Sanctum::actingAs($owner);

        $this->postJson('/api/owner/products', [
            'category_id' => $category->id,
            'name' => 'Too Many Temperature Options',
            'temperature_options' => ['HOT', 'ICED', 'HOT'],
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
            'prices' => [
                [
                    'sales_channel' => 'OFFLINE',
                    'price' => 18000,
                ],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('temperature_options');

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'CREATE_PRODUCT',
        ]);
    }

    public function test_product_update_rejects_more_temperature_options_than_supported(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Temperature Update Owner',
            'email' => 'temperature-bounds-update@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $ownerRole->id,
        ]);

        $product = $this->createProduct();

        Sanctum::actingAs($owner);

        $this->putJson("/api/owner/products/{$product->id}", [
            'temperature_options' => ['HOT', 'ICED', 'HOT'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('temperature_options');

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'temperature_options' => null,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_PRODUCT',
            'entity_id' => $product->id,
        ]);
    }

}
