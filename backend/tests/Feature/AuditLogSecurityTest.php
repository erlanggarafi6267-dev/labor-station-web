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

    public function test_owner_can_search_audit_logs_case_insensitively_on_sqlite(): void
    {
        $owner = $this->createUser(
            'owner',
            'audit-search-owner@example.com'
        );

        AuditLog::create([
            'user_id' => $owner->id,
            'action' => 'EXPENSE_CREATED',
            'entity_type' => 'EXPENSE',
            'entity_id' => 10,
            'metadata' => ['description' => 'Milk purchase'],
            'created_at' => now(),
        ]);

        AuditLog::create([
            'user_id' => $owner->id,
            'action' => 'LOGIN_SUCCESS',
            'entity_type' => 'AUTH',
            'entity_id' => null,
            'metadata' => [],
            'created_at' => now(),
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/owner/audit-logs?search=expense')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.action', 'EXPENSE_CREATED');
    }

    public function test_guest_cannot_access_audit_logs(): void
    {
        $this->getJson('/api/owner/audit-logs')
            ->assertUnauthorized();
    }

    public function test_audit_logs_cannot_be_updated_or_deleted_through_eloquent(): void
    {
        $user = $this->createUser(
            'owner',
            'audit-immutable-owner@example.com'
        );

        $log = AuditLog::create([
            'user_id' => $user->id,
            'action' => 'IMMUTABLE_TEST',
            'entity_type' => 'TEST',
            'entity_id' => 99,
            'metadata' => ['safe' => true],
            'created_at' => now(),
        ]);

        try {
            $log->update(['action' => 'ALTERED']);
            $this->fail('Audit log update should be rejected.');
        } catch (\LogicException $exception) {
            $this->assertSame('Audit logs are immutable.', $exception->getMessage());
        }

        try {
            $log->delete();
            $this->fail('Audit log deletion should be rejected.');
        } catch (\LogicException $exception) {
            $this->assertSame('Audit logs are immutable.', $exception->getMessage());
        }

        $this->assertDatabaseHas('audit_logs', [
            'id' => $log->id,
            'action' => 'IMMUTABLE_TEST',
            'entity_type' => 'TEST',
            'entity_id' => 99,
        ]);
    }

}
