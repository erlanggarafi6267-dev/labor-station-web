<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserPermissionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $staffRole = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $this->owner = User::factory()->create([
            'role_id' => $ownerRole->id,
        ]);

        $this->staff = User::factory()->create([
            'role_id' => $staffRole->id,
        ]);
    }

    public function test_non_owner_cannot_manage_user_permissions(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->putJson('/api/owner/users/' . $this->staff->id . '/permissions', [
                'permissions' => [],
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_owner_permission_update_records_audit_and_grant_actor(): void
    {
        $permission = Permission::create([
            'name' => 'View Expense',
            'slug' => 'expense.view',
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->putJson('/api/owner/users/' . $this->staff->id . '/permissions', [
                'permissions' => ['expense.view'],
            ])
            ->assertOk()
            ->assertJsonPath('data.permissions.0.slug', 'expense.view');

        $this->assertDatabaseHas('user_permissions', [
            'user_id' => $this->staff->id,
            'permission_id' => $permission->id,
            'granted_by' => $this->owner->id,
        ]);

        $audit = AuditLog::query()
            ->where('action', 'UPDATE_USER_PERMISSIONS')
            ->firstOrFail();

        $this->assertSame($this->owner->id, $audit->user_id);
        $this->assertSame($this->staff->id, $audit->entity_id);
        $this->assertSame([], $audit->metadata['before']);
        $this->assertSame(['expense.view'], $audit->metadata['after']);
    }

    public function test_owner_account_permissions_cannot_be_modified(): void
    {
        $this->actingAs($this->owner, 'sanctum')
            ->putJson('/api/owner/users/' . $this->owner->id . '/permissions', [
                'permissions' => [],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_unknown_permission_slug_is_rejected_without_changing_existing_grants(): void
    {
        $existing = Permission::create([
            'name' => 'View Expense',
            'slug' => 'expense.view',
        ]);

        $this->staff->permissions()->attach($existing->id, [
            'granted_by' => $this->owner->id,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->putJson('/api/owner/users/' . $this->staff->id . '/permissions', [
                'permissions' => ['permission.does-not-exist'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('permissions.0');

        $this->assertDatabaseHas('user_permissions', [
            'user_id' => $this->staff->id,
            'permission_id' => $existing->id,
            'granted_by' => $this->owner->id,
        ]);

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_unauthenticated_request_cannot_read_or_change_user_permissions(): void
    {
        $this->getJson('/api/owner/users')
            ->assertUnauthorized();

        $this->putJson('/api/owner/users/' . $this->staff->id . '/permissions', [
            'permissions' => [],
        ])->assertUnauthorized();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_permission_revocation_is_audited_with_before_and_after_state(): void
    {
        $permission = Permission::create([
            'name' => 'View Expense',
            'slug' => 'expense.view',
        ]);

        $this->staff->permissions()->attach($permission->id, [
            'granted_by' => $this->owner->id,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->putJson('/api/owner/users/' . $this->staff->id . '/permissions', [
                'permissions' => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.permissions', []);

        $this->assertDatabaseMissing('user_permissions', [
            'user_id' => $this->staff->id,
            'permission_id' => $permission->id,
        ]);

        $audit = AuditLog::query()
            ->where('action', 'UPDATE_USER_PERMISSIONS')
            ->firstOrFail();

        $this->assertSame(['expense.view'], $audit->metadata['before']);
        $this->assertSame([], $audit->metadata['after']);
    }


    public function test_user_permission_list_detail_and_update_responses_use_allowlists(): void
    {
        $permission = Permission::create([
            'name' => 'View Expense',
            'slug' => 'expense.view',
        ]);
        $this->staff->permissions()->attach($permission->id, [
            'granted_by' => $this->owner->id,
        ]);

        $list = $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/owner/users')
            ->assertOk()
            ->json('data.0');

        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'email', 'role', 'permissions'],
            array_keys($list)
        );
        $this->assertSame(['expense.view'], $list['permissions']);

        $detail = $this->getJson('/api/owner/users/' . $this->staff->id . '/permissions')
            ->assertOk()
            ->json('data');

        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'email', 'role', 'permissions'],
            array_keys($detail)
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'slug'],
            array_keys($detail['permissions'][0])
        );

        $updated = $this->putJson('/api/owner/users/' . $this->staff->id . '/permissions', [
            'permissions' => ['expense.view'],
        ])->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'role', 'permissions'],
            array_keys($updated)
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'slug'],
            array_keys($updated['permissions'][0])
        );
        $this->assertArrayNotHasKey('pivot', $updated['permissions'][0]);
        $this->assertArrayNotHasKey('email', $updated);
    }

}