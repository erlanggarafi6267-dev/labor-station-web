<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserPermissionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createRole(string $slug): Role
    {
        return Role::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
        ]);
    }

    private function createUser(?Role $role, string $email): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role?->id,
        ]);
    }

    private function createPermission(): Permission
    {
        return Permission::create([
            'name' => 'Melihat Produk',
            'slug' => 'product.view',
        ]);
    }

    public function test_controller_denies_permission_update_before_validation_for_non_owner(): void
    {
        $staffRole = $this->createRole('staff');
        $staff = $this->createUser($staffRole, 'permission-probe-staff@example.com');
        $target = $this->createUser($staffRole, 'permission-probe-target@example.com');

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->putJson("/api/owner/users/{$target->id}/permissions", [
                'permissions' => 'not-an-array',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('user_permissions', 0);
    }

    public function test_user_without_role_cannot_use_direct_permission(): void
    {
        $user = $this->createUser(null, 'norole@example.com');
        $permission = $this->createPermission();

        $user->permissions()->attach($permission->id);

        $this->assertFalse(
            $user->fresh()->hasPermission('product.view')
        );
    }

    public function test_unknown_role_cannot_use_direct_permission(): void
    {
        $role = $this->createRole('cashier');
        $user = $this->createUser($role, 'cashier@example.com');
        $permission = $this->createPermission();

        $user->permissions()->attach($permission->id);

        $this->assertFalse(
            $user->fresh()->hasPermission('product.view')
        );
    }

    public function test_admin_requires_assigned_permission(): void
    {
        $role = $this->createRole('admin');
        $user = $this->createUser($role, 'admin@example.com');

        $this->createPermission();

        $this->assertFalse(
            $user->hasPermission('product.view')
        );

        $user->permissions()->attach(
            Permission::where('slug', 'product.view')->first()->id
        );

        $this->assertTrue(
            $user->fresh()->hasPermission('product.view')
        );
    }

    public function test_staff_requires_assigned_permission(): void
    {
        $role = $this->createRole('staff');
        $user = $this->createUser($role, 'staff@example.com');

        $this->createPermission();

        $this->assertFalse(
            $user->hasPermission('product.view')
        );

        $user->permissions()->attach(
            Permission::where('slug', 'product.view')->first()->id
        );

        $this->assertTrue(
            $user->fresh()->hasPermission('product.view')
        );
    }

    public function test_controller_rechecks_owner_role_before_changing_permissions(): void
    {
        $adminRole = $this->createRole('admin');
        $staffRole = $this->createRole('staff');

        $admin = $this->createUser(
            $adminRole,
            'permission-controller-admin@example.com'
        );
        $staff = $this->createUser(
            $staffRole,
            'permission-controller-staff@example.com'
        );
        $permission = $this->createPermission();

        $response = $this
            ->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($admin, 'sanctum')
            ->putJson(
                "/api/owner/users/{$staff->id}/permissions",
                ['permissions' => [$permission->slug]]
            );

        $response->assertForbidden();

        $this->assertDatabaseMissing('user_permissions', [
            'user_id' => $staff->id,
            'permission_id' => $permission->id,
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_USER_PERMISSIONS',
            'entity_type' => 'USER',
            'entity_id' => $staff->id,
        ]);
    }

    public function test_read_endpoints_recheck_owner_role_without_role_middleware(): void
    {
        $adminRole = $this->createRole('admin');
        $staffRole = $this->createRole('staff');

        $admin = $this->createUser(
            $adminRole,
            'permission-read-admin@example.com'
        );
        $staff = $this->createUser(
            $staffRole,
            'permission-read-staff@example.com'
        );

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($admin, 'sanctum')
            ->getJson('/api/owner/users')
            ->assertForbidden();

        $this->getJson(
            "/api/owner/users/{$staff->id}/permissions"
        )->assertForbidden();
    }

    public function test_owner_has_full_permission_access(): void
    {
        $role = $this->createRole('owner');
        $user = $this->createUser($role, 'owner@example.com');

        $this->assertTrue(
            $user->hasPermission('permission.not.registered')
        );
    }
    public function test_loaded_owner_relation_cannot_preserve_owner_permissions_after_demotion(): void
    {
        $ownerRole = $this->createRole('owner');
        $staffRole = $this->createRole('staff');
        $owner = $this->createUser($ownerRole, 'stale-owner@example.com');

        // Simulate a long-lived authenticated model with a cached owner role.
        $owner->load('role');

        User::query()
            ->whereKey($owner->id)
            ->update(['role_id' => $staffRole->id]);

        $this->assertFalse(
            $owner->hasPermission('permission.not.registered')
        );
    }

    public function test_owner_route_uses_persisted_role_not_cached_relation(): void
    {
        $ownerRole = $this->createRole('owner');
        $staffRole = $this->createRole('staff');
        $owner = $this->createUser($ownerRole, 'stale-route-owner@example.com');

        $owner->load('role');

        User::query()
            ->whereKey($owner->id)
            ->update(['role_id' => $staffRole->id]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/dashboard')
            ->assertForbidden();
    }

    public function test_permission_route_does_not_trust_cached_owner_role(): void
    {
        $ownerRole = $this->createRole('owner');
        $staffRole = $this->createRole('staff');
        $owner = $this->createUser($ownerRole, 'stale-permission-owner@example.com');

        $owner->load('role');

        User::query()
            ->whereKey($owner->id)
            ->update(['role_id' => $staffRole->id]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/products')
            ->assertForbidden();
    }

    public function test_me_endpoint_returns_current_database_role_after_cached_role_changes(): void
    {
        $ownerRole = $this->createRole('owner');
        $staffRole = $this->createRole('staff');
        $owner = $this->createUser($ownerRole, 'me-stale-role@example.com');
        $permission = $this->createPermission();

        $owner->load('role');
        User::query()
            ->whereKey($owner->id)
            ->update(['role_id' => $staffRole->id]);
        $owner->permissions()->attach($permission->id);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.role', 'staff')
            ->assertJsonPath('user.permissions.0', 'product.view');
    }


    public function test_permission_update_rejects_oversized_permission_arrays(): void
    {
        $ownerRole = $this->createRole('owner');
        $staffRole = $this->createRole('staff');
        $owner = $this->createUser($ownerRole, 'owner-large-permissions@example.com');
        $staff = $this->createUser($staffRole, 'staff-large-permissions@example.com');

        $response = $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/users/{$staff->id}/permissions", [
                'permissions' => array_fill(0, 101, 'product.view'),
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['permissions']);

        $this->assertDatabaseCount('user_permissions', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }


}
