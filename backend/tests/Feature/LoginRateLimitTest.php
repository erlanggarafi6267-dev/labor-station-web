<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LoginRateLimitTest extends TestCase
{
    use RefreshDatabase;
    public function test_login_limiter_applies_ip_and_normalized_email_buckets(): void
    {
        $limiter = RateLimiter::limiter('login');

        $firstRequest = Request::create(
            '/api/login',
            'POST',
            ['email' => '  Cashier@Example.com  '],
            [],
            [],
            ['REMOTE_ADDR' => '192.0.2.10']
        );

        $sameAccountRequest = Request::create(
            '/api/login',
            'POST',
            ['email' => 'cashier@example.com'],
            [],
            [],
            ['REMOTE_ADDR' => '192.0.2.10']
        );

        $otherIpRequest = Request::create(
            '/api/login',
            'POST',
            ['email' => 'cashier@example.com'],
            [],
            [],
            ['REMOTE_ADDR' => '192.0.2.11']
        );

        $firstLimits = $limiter($firstRequest);
        $sameAccountLimits = $limiter($sameAccountRequest);
        $otherIpLimits = $limiter($otherIpRequest);

        $this->assertCount(2, $firstLimits);
        $this->assertSame(5, $firstLimits[0]->maxAttempts);
        $this->assertSame(10, $firstLimits[1]->maxAttempts);

        // Same source IP and normalized account share both buckets.
        $this->assertSame($firstLimits[0]->key, $sameAccountLimits[0]->key);
        $this->assertSame($firstLimits[1]->key, $sameAccountLimits[1]->key);

        // Changing IP does not bypass the per-account bucket.
        $this->assertNotSame($firstLimits[0]->key, $otherIpLimits[0]->key);
        $this->assertSame($firstLimits[1]->key, $otherIpLimits[1]->key);

        // Email is never embedded in the cache key.
        $this->assertStringNotContainsString(
            'cashier@example.com',
            $firstLimits[1]->key
        );
    }

    public function test_login_route_uses_named_login_limiter(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === 'api/login'
                && in_array('POST', $route->methods(), true));

        $this->assertNotNull($route);
        $this->assertContains('throttle:login', $route->gatherMiddleware());
    }
    public function test_login_rejects_oversized_email_and_password_before_authentication(): void
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        User::create([
            'name' => 'Login Validation User',
            'email' => 'login-validation@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $this->postJson('/api/login', [
            'email' => str_repeat('a', 250) . '@example.com',
            'password' => 'TestPassword2026!',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->postJson('/api/login', [
            'email' => 'login-validation@example.com',
            'password' => str_repeat('x', 256),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount('audit_logs', 0);
    }


    public function test_failed_login_audit_stores_hmac_fingerprint_not_raw_email(): void
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        User::create([
            'name' => 'Privacy Test User',
            'email' => 'privacy-login@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $this->postJson('/api/login', [
            'email' => ' Privacy-Login@Example.com ',
            'password' => 'WrongPassword2026!',
        ])->assertUnprocessable();

        $log = AuditLog::query()
            ->where('action', 'LOGIN_FAILED')
            ->latest('id')
            ->firstOrFail();

        $this->assertArrayNotHasKey('email', $log->metadata);
        $this->assertSame(
            hash_hmac(
                'sha256',
                'privacy-login@example.com',
                (string) config('app.key')
            ),
            $log->metadata['email_fingerprint']
        );
    }


    public function test_logout_revokes_the_exact_sanctum_personal_access_token(): void
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Token Logout User',
            'email' => 'token-logout@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $plainTextToken = $user->createToken('test-session')->plainTextToken;
        $tokenId = $user->tokens()->where('name', 'test-session')->value('id');

        $this->withToken($plainTextToken)
            ->postJson('/api/logout')
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $tokenId,
        ]);
    }


}
