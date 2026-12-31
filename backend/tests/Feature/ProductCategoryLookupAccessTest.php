<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductCategoryLookupAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_view_permission_can_read_minimal_category_catalog(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $user = User::create([
            'name' => 'Catalog Reader',
            'email' => 'catalog-reader@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);
        $permission = Permission::create(['name' => 'View products', 'slug' => 'product.view']);
        $user->permissions()->attach($permission->id, ['granted_by' => $user->id]);
        Category::create(['name' => 'Coffee', 'slug' => 'coffee', 'is_active' => true]);

        Sanctum::actingAs($user);

        $this->getJson('/api/product-categories?status=all')
            ->assertOk()
            ->assertJsonPath('data.data.0.name', 'Coffee');
    }

    public function test_user_without_product_view_permission_cannot_read_category_catalog(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $user = User::create([
            'name' => 'No Catalog Access',
            'email' => 'no-catalog-access@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);
        Category::create(['name' => 'Coffee', 'slug' => 'coffee', 'is_active' => true]);

        Sanctum::actingAs($user);

        $this->getJson('/api/product-categories')->assertForbidden();
    }
}
