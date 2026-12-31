<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnerRouteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleSlug, string $email): User
    {
        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucfirst($roleSlug)]
        );

        return User::create([
            'name' => ucfirst($roleSlug) . ' Test',
            'email' => $email,
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);
    }

    public function test_staff_cannot_access_owner_only_resources_or_change_user_permissions(): void
    {
        $staff = $this->createUser('staff', 'staff-owner-boundary@example.test');
        $target = $this->createUser('admin', 'admin-owner-boundary@example.test');
        $permission = Permission::create([
            'name' => 'View transactions',
            'slug' => 'transaction.view',
        ]);

        Sanctum::actingAs($staff);

        $this->getJson('/api/owner/users')->assertForbidden();
        $this->getJson('/api/owner/audit-logs')->assertForbidden();
        $this->getJson('/api/owner/dashboard')->assertForbidden();

        $this->putJson("/api/owner/users/{$target->id}/permissions", [
            'permissions' => ['transaction.view'],
        ])->assertForbidden();

        $this->assertDatabaseMissing('user_permissions', [
            'user_id' => $target->id,
            'permission_id' => $permission->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'USER_PERMISSIONS_UPDATED',
            'entity_id' => $target->id,
        ]);
    }

    public function test_owner_cannot_assign_unknown_permission_slugs(): void
    {
        $owner = $this->createUser('owner', 'owner-invalid-permission@example.test');
        $staff = $this->createUser('staff', 'staff-invalid-permission@example.test');

        Sanctum::actingAs($owner);

        $this->putJson("/api/owner/users/{$staff->id}/permissions", [
            'permissions' => ['transaction.superuser'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['permissions.0']);

        $this->assertDatabaseMissing('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'USER_PERMISSIONS_UPDATED',
            'entity_id' => $staff->id,
        ]);
        $this->assertDatabaseCount('user_permissions', 0);
    }

    public function test_owner_cannot_manage_another_owner_permission_set(): void
    {
        $owner = $this->createUser('owner', 'owner-operator@example.test');
        $otherOwner = $this->createUser('owner', 'owner-target@example.test');
        $permission = Permission::create([
            'name' => 'View transactions',
            'slug' => 'transaction.view',
        ]);

        Sanctum::actingAs($owner);

        $this->getJson("/api/owner/users/{$otherOwner->id}/permissions")
            ->assertUnprocessable();

        $this->putJson("/api/owner/users/{$otherOwner->id}/permissions", [
            'permissions' => ['transaction.view'],
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('user_permissions', [
            'user_id' => $otherOwner->id,
            'permission_id' => $permission->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'USER_PERMISSIONS_UPDATED',
            'entity_id' => $otherOwner->id,
        ]);
    }

    public function test_stale_owner_role_cache_cannot_access_owner_routes_after_role_downgrade(): void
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
            'name' => 'Stale Owner Session',
            'email' => 'stale-owner-session@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $ownerRole->id,
        ]);

        $user->load('role');

        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $user->id)
            ->update(['role_id' => $staffRole->id]);

        Sanctum::actingAs($user);

        $this->getJson('/api/owner/users')
            ->assertForbidden();

        $this->getJson('/api/owner/audit-logs')
            ->assertForbidden();
    }


    public function test_owner_user_list_is_paginated_without_changing_data_array_shape(): void
    {
        $owner = $this->createUser('owner', 'owner-pagination@example.test');
        $this->createUser('staff', 'staff-pagination@example.test');
        $this->createUser('admin', 'admin-pagination@example.test');
        $this->createUser('cashier', 'cashier-pagination@example.test');

        Sanctum::actingAs($owner);

        $firstPage = $this->getJson('/api/owner/users?per_page=1')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    ['id', 'name', 'email', 'role', 'permissions'],
                ],
                'pagination' => [
                    'current_page',
                    'per_page',
                    'total',
                    'last_page',
                ],
            ])
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.per_page', 1)
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.last_page', 2)
            ->assertJsonPath('data.0.role', 'admin');

        $this->getJson('/api/owner/users?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('data.0.role', 'staff');
    }

    public function test_owner_user_list_rejects_page_sizes_above_hard_limit(): void
    {
        $owner = $this->createUser('owner', 'owner-pagination-limit@example.test');

        Sanctum::actingAs($owner);

        $this->getJson('/api/owner/users?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    }

}
