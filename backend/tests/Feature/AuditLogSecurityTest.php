<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleSlug, string $email): User
    {
        $role = Role::create([
            'name' => ucfirst($roleSlug),
            'slug' => $roleSlug,
        ]);

        return User::create([
            'name' => 'Audit Test User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    public function test_audit_log_controller_rechecks_owner_role_when_middleware_is_bypassed(): void
    {
        $staff = $this->createUser('staff', 'audit-staff@example.com');

        $this->withoutMiddleware(EnsureUserHasRole::class);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/audit-logs')
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/owner/audit-logs/1')
            ->assertForbidden();
    }

    public function test_audit_log_response_uses_allowlisted_actor_fields(): void
    {
        $owner = $this->createUser('owner', 'audit-owner@example.com');

        $log = AuditLog::create([
            'user_id' => $owner->id,
            'action' => 'TEST_ACTION',
            'entity_type' => 'TEST',
            'entity_id' => 10,
            'metadata' => [
                'source' => 'security-test',
                'access_token' => 'must-not-leak',
                'nested' => ['password' => 'must-not-leak'],
            ],
            'created_at' => now(),
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/audit-logs?search=TEST_ACTION')
            ->assertOk()
            ->assertJsonPath('data.data.0.action', 'TEST_ACTION')
            ->assertJsonPath('data.data.0.user.name', 'Audit Test User')
            ->assertJsonMissingPath('data.data.0.user.email')
            ->assertJsonMissingPath('data.data.0.metadata.access_token')
            ->assertJsonMissingPath('data.data.0.metadata.nested.password');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/audit-logs/' . $log->id)
            ->assertOk()
            ->assertJsonPath('data.user.id', $owner->id)
            ->assertJsonMissingPath('data.user.email');
    }
}
