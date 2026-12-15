<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Models\Category;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(
        string $email,
        array $permissions = []
    ): User {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Category Test User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        foreach ($permissions as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => ucwords(str_replace('.', ' ', $slug))]
            );

            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function createCategory(): Category
    {
        return Category::create([
            'name' => 'Minuman Test',
            'slug' => 'minuman-test',
            'description' => 'Kategori pengujian.',
            'is_active' => true,
        ]);
    }

    public function test_controller_rechecks_category_permission_for_all_mutations(): void
    {
        $staff = $this->createUser(
            'category-no-permission@example.com'
        );
        $category = $this->createCategory();

        $create = $this
            ->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->postJson('/api/owner/categories', [
                'name' => 'Makanan Test',
                'description' => 'Percobaan tanpa permission.',
            ]);

        $create->assertForbidden();

        $update = $this->putJson(
            "/api/owner/categories/{$category->id}",
            ['name' => 'Kategori Diubah']
        );

        $update->assertForbidden();

        $delete = $this->deleteJson(
            "/api/owner/categories/{$category->id}"
        );

        $delete->assertForbidden();

        $this->assertDatabaseCount('categories', 1);
        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Minuman Test',
            'slug' => 'minuman-test',
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'entity_type' => 'CATEGORY',
        ]);
    }

    public function test_staff_with_category_permission_can_create_category(): void
    {
        $staff = $this->createUser(
            'category-with-permission@example.com',
            ['category.manage']
        );

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/owner/categories', [
                'name' => 'Makanan Test',
                'description' => 'Kategori makanan.',
            ]);

        $response->assertCreated();

        $this->assertDatabaseHas('categories', [
            'name' => 'Makanan Test',
            'slug' => 'makanan-test',
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $staff->id,
            'action' => 'CREATE_CATEGORY',
            'entity_type' => 'CATEGORY',
        ]);
    }

    public function test_category_update_description_is_bounded(): void
    {
        $staff = $this->createUser(
            'category-update-long-description@example.com',
            ['category.manage']
        );
        $category = $this->createCategory();

        $response = $this->actingAs($staff, 'sanctum')
            ->putJson("/api/owner/categories/{$category->id}", [
                'description' => str_repeat('B', 5001),
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['description']);

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'description' => 'Kategori pengujian.',
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_CATEGORY',
            'entity_id' => $category->id,
        ]);
    }

    public function test_category_description_is_bounded(): void
    {
        $staff = $this->createUser(
            'category-long-description@example.com',
            ['category.manage']
        );

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/owner/categories', [
                'name' => 'Kategori Dengan Deskripsi Panjang',
                'description' => str_repeat('A', 5001),
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['description']);

        $this->assertDatabaseMissing('categories', [
            'name' => 'Kategori Dengan Deskripsi Panjang',
        ]);
    }



    public function test_category_controller_denies_access_before_validation_or_resource_lookup(): void
    {
        $staff = $this->createUser(
            'category-preflight-no-permission@example.com'
        );
        $category = $this->createCategory();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->postJson('/api/owner/categories', [
                'name' => '',
                'description' => str_repeat('X', 6000),
            ])
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->putJson('/api/owner/categories/999999', [
                'name' => '',
            ])
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->deleteJson('/api/owner/categories/999999')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/categories')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/categories/999999')
            ->assertForbidden();

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Minuman Test',
        ]);
        $this->assertDatabaseCount('categories', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }


}
