<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryAndAuditAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleSlug, string $email): User
    {
        $role = Role::create([
            'name' => ucfirst($roleSlug),
            'slug' => $roleSlug,
        ]);

        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function createCategory(): Category
    {
        return Category::create([
            'name' => 'Minuman',
            'slug' => 'minuman',
            'description' => 'Kategori minuman',
            'is_active' => true,
        ]);
    }

    public function test_category_list_rechecks_permission_when_middleware_is_bypassed(): void
    {
        $user = $this->createUser('staff', 'category-read-list@example.com');
        $this->createCategory();

        $response = $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/owner/categories');

        $response->assertForbidden();
    }

    public function test_category_detail_rechecks_permission_when_middleware_is_bypassed(): void
    {
        $user = $this->createUser('staff', 'category-read-detail@example.com');
        $category = $this->createCategory();

        $response = $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->getJson("/api/owner/categories/{$category->id}");

        $response->assertForbidden();
    }

    public function test_category_create_rechecks_permission_inside_transaction(): void
    {
        $user = $this->createUser('staff', 'category-create@example.com');

        $response = $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->postJson('/api/owner/categories', [
                'name' => 'Kategori Tanpa Izin',
                'is_active' => true,
            ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('categories', [
            'name' => 'Kategori Tanpa Izin',
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_category_update_rechecks_permission_inside_transaction(): void
    {
        $user = $this->createUser('staff', 'category-update@example.com');
        $category = $this->createCategory();

        $response = $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->putJson("/api/owner/categories/{$category->id}", [
                'name' => 'Kategori Diubah Tanpa Izin',
            ]);

        $response->assertForbidden();
        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Minuman',
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_category_delete_rechecks_permission_inside_transaction(): void
    {
        $user = $this->createUser('staff', 'category-delete@example.com');
        $category = $this->createCategory();

        $response = $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->deleteJson("/api/owner/categories/{$category->id}");

        $response->assertForbidden();
        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_non_owner_cannot_read_audit_logs_even_if_role_middleware_is_bypassed(): void
    {
        $user = $this->createUser('admin', 'audit-admin@example.com');

        $response = $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($user, 'sanctum')
            ->getJson('/api/owner/audit-logs');

        $response->assertForbidden();
    }

    public function test_non_owner_cannot_read_audit_log_detail_even_if_role_middleware_is_bypassed(): void
    {
        $user = $this->createUser('staff', 'audit-staff@example.com');
        $actor = $this->createUser('owner', 'audit-owner@example.com');
        $log = AuditLog::create([
            'user_id' => $actor->id,
            'action' => 'TEST_ACTION',
            'entity_type' => 'TEST',
            'entity_id' => 1,
            'metadata' => ['safe' => true],
            'created_at' => now(),
        ]);

        $response = $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($user, 'sanctum')
            ->getJson("/api/owner/audit-logs/{$log->id}");

        $response->assertForbidden();
    }
}
