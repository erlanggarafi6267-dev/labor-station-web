<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryManagementSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $this->staff = User::factory()->create([
            'role_id' => $role->id,
        ]);

        $this->category = Category::create([
            'name' => 'Coffee',
            'slug' => 'coffee',
            'is_active' => true,
        ]);
    }

    private function grantCategoryManagement(): void
    {
        $permission = Permission::firstOrCreate(
            ['slug' => 'category.manage'],
            ['name' => 'Manage Categories']
        );

        $this->staff->permissions()->attach($permission->id);
    }

    public function test_category_routes_reject_staff_without_permission_before_resolving_ids(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/owner/categories')
            ->assertForbidden();

        $this->getJson('/api/owner/categories/' . $this->category->id)
            ->assertForbidden();

        $this->getJson('/api/owner/categories/999999')
            ->assertForbidden();

        $this->postJson('/api/owner/categories', [
            'name' => 'Unauthorized Category',
        ])->assertForbidden();

        $this->putJson('/api/owner/categories/' . $this->category->id, [
            'name' => 'Unauthorized Rename',
        ])->assertForbidden();

        $this->deleteJson('/api/owner/categories/' . $this->category->id)
            ->assertForbidden();

        $this->assertDatabaseCount('categories', 1);
        $this->assertDatabaseHas('categories', [
            'id' => $this->category->id,
            'name' => 'Coffee',
            'slug' => 'coffee',
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_staff_with_category_permission_can_create_update_and_delete_empty_category(): void
    {
        $this->grantCategoryManagement();

        $created = $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/owner/categories', [
                'name' => 'Hot Drinks',
                'description' => 'Hot beverage category.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'hot-drinks');

        $categoryId = $created->json('data.id');

        $this->putJson('/api/owner/categories/' . $categoryId, [
            'name' => 'Warm Drinks',
            'description' => 'Updated category description.',
        ])
            ->assertOk()
            ->assertJsonPath('data.slug', 'warm-drinks');

        $this->deleteJson('/api/owner/categories/' . $categoryId)
            ->assertOk();

        $this->assertDatabaseMissing('categories', [
            'id' => $categoryId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->staff->id,
            'action' => 'CREATE_CATEGORY',
            'entity_type' => 'CATEGORY',
            'entity_id' => $categoryId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->staff->id,
            'action' => 'UPDATE_CATEGORY',
            'entity_type' => 'CATEGORY',
            'entity_id' => $categoryId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->staff->id,
            'action' => 'DELETE_CATEGORY',
            'entity_type' => 'CATEGORY',
            'entity_id' => $categoryId,
        ]);
        $this->assertDatabaseCount('audit_logs', 3);
    }

    public function test_category_with_soft_deleted_product_cannot_be_deleted(): void
    {
        $this->grantCategoryManagement();

        $product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Archived Coffee',
            'slug' => 'archived-coffee',
            'is_active' => false,
        ]);
        $product->delete();

        $this->actingAs($this->staff, 'sanctum')
            ->deleteJson('/api/owner/categories/' . $this->category->id)
            ->assertUnprocessable();

        $this->assertDatabaseHas('categories', [
            'id' => $this->category->id,
            'name' => 'Coffee',
        ]);
        $this->assertSoftDeleted('products', [
            'id' => $product->id,
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_category_list_show_create_and_update_responses_use_allowlists(): void
    {
        $this->grantCategoryManagement();

        $expectedKeys = [
            'id', 'name', 'slug', 'description', 'is_active',
            'products_count', 'created_at', 'updated_at',
        ];

        $list = $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/owner/categories')
            ->assertOk();
        $this->assertEqualsCanonicalizing($expectedKeys, array_keys($list->json('data.data.0')));

        $detail = $this->getJson('/api/owner/categories/' . $this->category->id)
            ->assertOk();
        $this->assertEqualsCanonicalizing($expectedKeys, array_keys($detail->json('data')));

        $created = $this->postJson('/api/owner/categories', [
            'name' => 'Tea',
            'description' => 'Tea drinks',
        ])->assertCreated();
        $this->assertEqualsCanonicalizing($expectedKeys, array_keys($created->json('data')));

        $updated = $this->putJson('/api/owner/categories/' . $this->category->id, [
            'description' => 'Updated description',
        ])->assertOk();
        $this->assertEqualsCanonicalizing($expectedKeys, array_keys($updated->json('data')));
    }

}