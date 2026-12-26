<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogAccessSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private AuditLog $auditLog;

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

        $this->auditLog = AuditLog::create([
            'user_id' => $this->staff->id,
            'action' => 'LOGIN_FAILED',
            'entity_type' => 'AUTH',
            'entity_id' => null,
            'metadata' => [
                'email' => $this->staff->email,
                'ip_address' => '192.0.2.25',
                'user_agent' => 'Audit test agent',
            ],
            'created_at' => now(),
        ]);
    }

    public function test_staff_cannot_read_audit_log_list_or_detail(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/owner/audit-logs')
            ->assertForbidden();

        $this->getJson('/api/owner/audit-logs/' . $this->auditLog->id)
            ->assertForbidden();

        $this->getJson('/api/owner/audit-logs/999999')
            ->assertForbidden();
    }

    public function test_unauthenticated_requests_cannot_read_audit_logs(): void
    {
        $this->getJson('/api/owner/audit-logs')
            ->assertUnauthorized();

        $this->getJson('/api/owner/audit-logs/' . $this->auditLog->id)
            ->assertUnauthorized();
    }

    public function test_owner_can_read_audit_log_metadata_and_actor_summary(): void
    {
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/owner/audit-logs')
            ->assertOk()
            ->assertJsonPath('data.data.0.action', 'LOGIN_FAILED')
            ->assertJsonPath('data.data.0.metadata.ip_address', '192.0.2.25')
            ->assertJsonPath('data.data.0.metadata.user_agent', 'Audit test agent')
            ->assertJsonPath('data.data.0.user.id', $this->staff->id)
            ->assertJsonPath('data.data.0.user.name', $this->staff->name)
            ->assertJsonPath('data.data.0.actor_name', $this->staff->name)
            ->assertJsonMissingPath('data.data.0.actor_user_id');

        $this->getJson('/api/owner/audit-logs/' . $this->auditLog->id)
            ->assertOk()
            ->assertJsonPath('data.metadata.email', $this->staff->email)
            ->assertJsonPath('data.metadata.ip_address', '192.0.2.25');
    }
    public function test_audit_log_retains_actor_name_and_searchability_after_user_deletion(): void
    {
        $actorName = $this->staff->name;
        $auditLogId = $this->auditLog->id;

        $this->staff->delete();

        $this->assertDatabaseHas('audit_logs', [
            'id' => $auditLogId,
            'user_id' => null,
            'actor_user_id' => $this->staff->id,
            'actor_name' => $actorName,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/owner/audit-logs?search=' . urlencode($actorName))
            ->assertOk()
            ->assertJsonPath('data.data.0.actor_name', $actorName)
            ->assertJsonPath('data.data.0.user', null);

        $this->getJson('/api/owner/audit-logs/' . $auditLogId)
            ->assertOk()
            ->assertJsonPath('data.actor_name', $actorName)
            ->assertJsonPath('data.user', null);
    }


    public function test_owner_audit_responses_use_explicit_allowlists(): void
    {
        $listResponse = $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/owner/audit-logs')
            ->assertOk();
        $listItem = $listResponse->json('data.data.0');

        $expectedKeys = [
            'id', 'actor_name', 'action', 'entity_type', 'entity_id',
            'metadata', 'created_at', 'user',
        ];
        $this->assertEqualsCanonicalizing($expectedKeys, array_keys($listItem));
        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'role'],
            array_keys($listItem['user'])
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'slug'],
            array_keys($listItem['user']['role'])
        );

        $detail = $this->getJson('/api/owner/audit-logs/' . $this->auditLog->id)
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing($expectedKeys, array_keys($detail));
        $this->assertArrayNotHasKey('user_id', $detail);
        $this->assertArrayNotHasKey('actor_user_id', $detail);
    }

}