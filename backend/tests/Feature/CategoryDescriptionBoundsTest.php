<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CategoryDescriptionBoundsTest extends TestCase
{
    use RefreshDatabase;

    private function authenticateOwner(): User
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Category Bounds Owner',
            'email' => 'category-bounds-owner@example.test',
            'password' => 'Strong-Category-Password-2026!',
            'role_id' => $role->id,
        ]);

        Sanctum::actingAs($owner);

        return $owner;
    }

    public function test_category_creation_rejects_description_above_server_limit(): void
    {
        $this->authenticateOwner();

        $this->postJson('/api/owner/categories', [
            'name' => 'Oversized Category Description',
            'description' => str_repeat('d', 2001),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('description');

        $this->assertDatabaseMissing('categories', [
            'name' => 'Oversized Category Description',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'CREATE_CATEGORY',
        ]);
    }

    public function test_category_update_rejects_description_above_server_limit_without_mutation(): void
    {
        $this->authenticateOwner();

        $category = Category::create([
            'name' => 'Bounded Category',
            'slug' => 'bounded-category',
            'description' => 'Existing description',
            'is_active' => true,
        ]);

        $this->putJson("/api/owner/categories/{$category->id}", [
            'description' => str_repeat('d', 2001),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('description');

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'description' => 'Existing description',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_CATEGORY',
            'entity_id' => $category->id,
        ]);
    }
}
