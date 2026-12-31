<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditLogFilteringTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_search_audit_logs_case_insensitively_with_end_date_only(): void
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Audit Owner',
            'email' => 'audit-owner@example.test',
            'password' => 'Strong-Audit-Password-2026!',
            'role_id' => $role->id,
        ]);

        AuditLog::create([
            'user_id' => $owner->id,
            'action' => 'LOGIN_SUCCESS',
            'entity_type' => 'AUTH',
            'entity_id' => null,
            'metadata' => [
                'email' => $owner->email,
                'source' => 'filter regression test',
            ],
            'created_at' => now(),
        ]);

        Sanctum::actingAs($owner);

        $this->getJson('/api/owner/audit-logs?date_to=' . now()->toDateString() . '&search=login')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.action', 'LOGIN_SUCCESS');
    }
}
