<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserPermissionAuditTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleSlug, string $email): User
    {
        $role = Role::create([
            'name' => ucfirst($roleSlug),
            'slug' => $roleSlug,
        ]);

        return User::create([
            'name' => ucfirst($roleSlug) . ' Test',
            'email' => $email,
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);
    }

    public function test_permission_replacement_is_audited_with_before_and_after_values(): void
    {
        $owner = $this->createUser('owner', 'owner-permission-audit@example.test');
        $staff = $this->createUser('staff', 'staff-permission-audit@example.test');
        $permission = Permission::create([
            'name' => 'View transactions',
            'slug' => 'transaction.view',
        ]);

        Sanctum::actingAs($owner);

        $this->putJson("/api/owner/users/{$staff->id}/permissions", [
            'permissions' => ['transaction.view'],
        ])->assertOk()
            ->assertJsonPath('data.permissions.0.slug', 'transaction.view');

        $audit = AuditLog::query()
            ->where('user_id', $owner->id)
            ->where('action', 'USER_PERMISSIONS_UPDATED')
            ->where('entity_type', 'USER')
            ->where('entity_id', $staff->id)
            ->firstOrFail();

        $this->assertSame([], $audit->metadata['before']);
        $this->assertSame(['transaction.view'], $audit->metadata['after']);

        $this->assertDatabaseHas('user_permissions', [
            'user_id' => $staff->id,
            'permission_id' => $permission->id,
            'granted_by' => $owner->id,
        ]);
    }

    public function test_permission_set_can_be_cleared_to_revoke_all_permissions(): void
    {
        $owner = $this->createUser('owner', 'owner-revoke-all@example.test');
        $staff = $this->createUser('staff', 'staff-revoke-all@example.test');
        $permission = Permission::create([
            'name' => 'View transactions',
            'slug' => 'transaction.view',
        ]);

        $staff->permissions()->attach($permission->id, [
            'granted_by' => $owner->id,
        ]);

        Sanctum::actingAs($owner);

        $this->putJson("/api/owner/users/{$staff->id}/permissions", [
            'permissions' => [],
        ])->assertOk()
            ->assertJsonCount(0, 'data.permissions');

        $this->assertDatabaseMissing('user_permissions', [
            'user_id' => $staff->id,
            'permission_id' => $permission->id,
        ]);

        $audit = AuditLog::query()
            ->where('user_id', $owner->id)
            ->where('action', 'USER_PERMISSIONS_UPDATED')
            ->where('entity_id', $staff->id)
            ->firstOrFail();

        $this->assertSame(['transaction.view'], $audit->metadata['before']);
        $this->assertSame([], $audit->metadata['after']);
    }

    public function test_permission_management_rejects_roles_outside_admin_and_staff(): void
    {
        $owner = $this->createUser('owner', 'owner-role-guard@example.test');
        $cashier = $this->createUser('cashier', 'cashier-role-guard@example.test');
        Permission::create([
            'name' => 'View transactions',
            'slug' => 'transaction.view',
        ]);

        Sanctum::actingAs($owner);

        $this->getJson("/api/owner/users/{$cashier->id}/permissions")
            ->assertUnprocessable();

        $this->putJson("/api/owner/users/{$cashier->id}/permissions", [
            'permissions' => ['transaction.view'],
        ])->assertUnprocessable();
    }

    public function test_permission_replacement_rejects_oversized_permission_arrays(): void
    {
        $owner = $this->createUser('owner', 'owner-permission-array-bound@example.test');
        $staff = $this->createUser('staff', 'staff-permission-array-bound@example.test');
        Permission::create([
            'name' => 'View transactions',
            'slug' => 'transaction.view',
        ]);

        Sanctum::actingAs($owner);

        $this->putJson("/api/owner/users/{$staff->id}/permissions", [
            'permissions' => array_fill(0, 101, 'transaction.view'),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('permissions');

        $this->assertDatabaseCount('user_permissions', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'USER_PERMISSIONS_UPDATED',
            'entity_id' => $staff->id,
        ]);
    }


    public function test_permission_replacement_rejects_overlong_permission_slugs(): void
    {
        $owner = $this->createUser('owner', 'owner-permission-slug-bound@example.test');
        $staff = $this->createUser('staff', 'staff-permission-slug-bound@example.test');

        Sanctum::actingAs($owner);

        $this->putJson("/api/owner/users/{$staff->id}/permissions", [
            'permissions' => [str_repeat('x', 101)],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('permissions.0');

        $this->assertDatabaseCount('user_permissions', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'USER_PERMISSIONS_UPDATED',
            'entity_id' => $staff->id,
        ]);
    }

}
