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

    public function test_audit_log_read_endpoints_recheck_owner_role_without_role_middleware(): void
    {
        $admin = $this->createUser(
            'admin',
            'audit-controller-admin@example.com'
        );
        $staff = $this->createUser(
            'staff',
            'audit-controller-staff@example.com'
        );

        $log = AuditLog::create([
            'user_id' => $staff->id,
            'action' => 'TEST_ACTIVITY',
            'entity_type' => 'TEST',
            'entity_id' => 1,
            'metadata' => ['context' => 'test'],
            'created_at' => now(),
        ]);

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($admin, 'sanctum')
            ->getJson('/api/owner/audit-logs')
            ->assertForbidden();

        $this->getJson("/api/owner/audit-logs/{$log->id}")
            ->assertForbidden();
    }

    public function test_guest_cannot_access_audit_logs(): void
    {
        $this->getJson('/api/owner/audit-logs')
            ->assertUnauthorized();
    }
}
