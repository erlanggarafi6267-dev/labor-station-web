<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserPermissionPreflightTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_owner_is_denied_before_permission_slug_validation_or_target_lookup(): void
    {
        $staffRole = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $staff = User::factory()->create(['role_id' => $staffRole->id]);

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/owner/users/999999/permissions', [
                'permissions' => ['permission.does-not-exist'],
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('user_permissions', 0);
    }
}
