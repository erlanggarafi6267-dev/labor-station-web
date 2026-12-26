<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthSessionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(): array
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Session Test User',
            'email' => 'session-user@example.test',
            'password' => 'Strong-Session-Password-2026!',
            'role_id' => $role->id,
        ]);

        return [$user, 'Strong-Session-Password-2026!'];
    }

    private function actAsSpa(): static
    {
        return $this->withHeader('Origin', 'http://localhost:3000')
            ->withHeader('Accept', 'application/json');
    }

    public function test_login_establishes_a_session_without_issuing_a_personal_access_token(): void
    {
        [$user, $password] = $this->createUserWithRole();

        $this->actAsSpa()
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => $password,
            ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.role', 'staff')
            ->assertJsonMissingPath('token');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $loginAudit = \\App\\Models\\AuditLog::query()
            ->where('user_id', $user->id)
            ->where('action', 'LOGIN_SUCCESS')
            ->firstOrFail();
        $this->assertArrayNotHasKey('email', $loginAudit->metadata);

        $this->actAsSpa()
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonMissingPath('user.password');
    }

    public function test_logout_invalidates_the_authenticated_session(): void
    {
        [$user, $password] = $this->createUserWithRole();

        $this->actAsSpa()->postJson('/api/login', [
            'email' => $user->email,
            'password' => $password,
        ])->assertOk();

        $this->assertAuthenticatedAs($user, 'web');

        $this->actAsSpa()
            ->postJson('/api/logout')
            ->assertOk();

        $this->assertGuest('web');

        // Force a fresh guard instance so the next request cannot pass
        // because of a user cached by the previous test request.
        \Illuminate\Support\Facades\Auth::forgetGuards();

        $this->actAsSpa()
            ->getJson('/api/me')
            ->assertUnauthorized();

        $logoutAudit = \\App\\Models\\AuditLog::query()
            ->where('user_id', $user->id)
            ->where('action', 'LOGOUT')
            ->firstOrFail();
        $this->assertArrayNotHasKey('email', $logoutAudit->metadata);
    }

    public function test_invalid_credentials_do_not_authenticate_and_are_audited_without_password(): void
    {
        [$user] = $this->createUserWithRole();

        $this->actAsSpa()
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'Wrong-Password-2026!',
            ])
            ->assertUnprocessable();

        $this->assertGuest('web');
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $audit = \App\Models\AuditLog::query()
            ->where('action', 'LOGIN_FAILED')
            ->where('user_id', $user->id)
            ->firstOrFail();

        $this->assertSame(
            hash_hmac('sha256', mb_strtolower(trim($user->email)), (string) config('app.key')),
            $audit->metadata['email_fingerprint']
        );
        $this->assertArrayNotHasKey('email', $audit->metadata);
        $this->assertArrayNotHasKey('password', $audit->metadata);
    }

    public function test_account_without_a_role_cannot_establish_a_session(): void
    {
        $user = User::create([
            'name' => 'Unassigned User',
            'email' => 'unassigned@example.test',
            'password' => 'Strong-Session-Password-2026!',
            'role_id' => null,
        ]);

        $this->actAsSpa()
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'Strong-Session-Password-2026!',
            ])
            ->assertForbidden();

        $this->assertGuest('web');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $blockedAudit = \\App\\Models\\AuditLog::query()
            ->where('user_id', $user->id)
            ->where('action', 'LOGIN_BLOCKED')
            ->firstOrFail();
        $this->assertSame(
            hash_hmac('sha256', mb_strtolower(trim($user->email)), (string) config('app.key')),
            $blockedAudit->metadata['email_fingerprint']
        );
        $this->assertArrayNotHasKey('email', $blockedAudit->metadata);
    }
    public function test_owner_access_is_revoked_when_database_role_changes_during_session(): void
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
            'name' => 'Role Change User',
            'email' => 'role-change@example.test',
            'password' => 'Strong-Session-Password-2026!',
            'role_id' => $ownerRole->id,
        ]);

        $this->actAsSpa()
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'Strong-Session-Password-2026!',
            ])
            ->assertOk();

        // The browser session remains valid, but authorization must use
        // the persisted role rather than the role captured at login time.
        $user->update(['role_id' => $staffRole->id]);
        \Illuminate\Support\Facades\Auth::forgetGuards();

        $this->actAsSpa()
            ->getJson('/api/owner/dashboard')
            ->assertForbidden();
    }

    public function test_login_rejects_oversized_email_and_password_before_authentication(): void
    {
        $this->actAsSpa()
            ->postJson('/api/login', [
                'email' => str_repeat('a', 250) . '@example.com',
                'password' => str_repeat('x', 256),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);

        $this->assertGuest('web');
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }


    public function test_login_account_limit_cannot_be_bypassed_by_rotating_source_ips(): void
    {
        [$user] = $this->createUserWithRole();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables([
                'REMOTE_ADDR' => '198.51.100.' . $attempt,
            ])->actAsSpa()
                ->postJson('/api/login', [
                    'email' => $user->email,
                    'password' => 'Incorrect-Password-2026!',
                ])
                ->assertUnprocessable();
        }

        $this->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.99',
        ])->actAsSpa()
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'Incorrect-Password-2026!',
            ])
            ->assertTooManyRequests();

        // The rejected sixth request must not reach the controller/audit log.
        $this->assertDatabaseCount('audit_logs', 5);
        $this->assertGuest('web');
    }

    public function test_login_ip_limit_still_applies_across_different_accounts(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables([
                'REMOTE_ADDR' => '192.0.2.45',
            ])->actAsSpa()
                ->postJson('/api/login', [
                    'email' => "unknown-{$attempt}@example.test",
                    'password' => 'Incorrect-Password-2026!',
                ])
                ->assertUnprocessable();
        }

        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.45',
        ])->actAsSpa()
            ->postJson('/api/login', [
                'email' => 'another-unknown@example.test',
                'password' => 'Incorrect-Password-2026!',
            ])
            ->assertTooManyRequests();

        $this->assertDatabaseCount('audit_logs', 5);
        $this->assertGuest('web');
    }


    public function test_authentication_audit_truncates_untrusted_user_agent_metadata(): void
    {
        [$user] = $this->createUserWithRole();

        $this->withHeader('User-Agent', str_repeat('ua-', 400))
            ->actAsSpa()
            ->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'Incorrect-Password-2026!',
            ])
            ->assertUnprocessable();

        $audit = \App\Models\AuditLog::query()
            ->where('action', 'LOGIN_FAILED')
            ->where('user_id', $user->id)
            ->firstOrFail();

        $this->assertSame(512, mb_strlen($audit->metadata['user_agent']));
        $this->assertSame(
            mb_substr(str_repeat('ua-', 400), 0, 512),
            $audit->metadata['user_agent']
        );
    }


    public function test_authenticated_api_rate_limit_is_per_account_and_not_shared_with_another_user(): void
    {
        [$user] = $this->createUserWithRole();
        Sanctum::actingAs($user);

        for ($attempt = 1; $attempt <= 120; $attempt++) {
            $this->withServerVariables([
                'REMOTE_ADDR' => '198.51.100.80',
            ])->actAsSpa()
                ->getJson('/api/me')
                ->assertOk();
        }

        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.80',
        ])->actAsSpa()
            ->getJson('/api/me')
            ->assertTooManyRequests()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');

        $role = Role::query()
            ->where('slug', 'staff')
            ->firstOrFail();

        $otherUser = User::create([
            'name' => 'Second API Rate Limit User',
            'email' => 'second-api-rate-limit@example.test',
            'password' => 'Strong-Session-Password-2026!',
            'role_id' => $role->id,
        ]);

        // Same source IP, different account: the first account's bucket must
        // not block this user while the wider IP bucket remains below its cap.
        Sanctum::actingAs($otherUser);

        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.80',
        ])->actAsSpa()
            ->getJson('/api/me')
            ->assertOk();
    }


    public function test_authenticated_api_ip_limit_applies_across_multiple_accounts(): void
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        for ($account = 1; $account <= 6; $account++) {
            $user = User::create([
                'name' => 'API IP Limit User ' . $account,
                'email' => 'api-ip-limit-' . $account . '@example.test',
                'password' => 'Strong-Session-Password-2026!',
                'role_id' => $role->id,
            ]);

            Sanctum::actingAs($user);

            for ($request = 1; $request <= 100; $request++) {
                $this->withServerVariables([
                    'REMOTE_ADDR' => '198.51.100.81',
                ])->actAsSpa()
                    ->getJson('/api/me')
                    ->assertOk();
            }
        }

        $seventhUser = User::create([
            'name' => 'Seventh API IP Limit User',
            'email' => 'api-ip-limit-7@example.test',
            'password' => 'Strong-Session-Password-2026!',
            'role_id' => $role->id,
        ]);

        Sanctum::actingAs($seventhUser);

        // All six account buckets remain below 120 requests; the shared IP
        // bucket is the limit that must reject this additional request.
        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.81',
        ])->actAsSpa()
            ->getJson('/api/me')
            ->assertTooManyRequests()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

}
