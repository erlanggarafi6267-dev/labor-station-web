<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Tests\TestCase;

class AuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Simulate a browser-origin SPA request so Sanctum starts the session.
        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000',
        ]);
    }

    private function createUser(
        string $email,
        ?string $roleSlug = 'staff'
    ): User {
        $role = $roleSlug
            ? Role::create([
                'name' => ucfirst($roleSlug),
                'slug' => $roleSlug,
            ])
            : null;

        return User::create([
            'name' => 'Auth Test User',
            'email' => $email,
            'password' => 'CorrectHorseBatteryStaple!2026',
            'role_id' => $role?->id,
        ]);
    }

    public function test_login_failure_does_not_disclose_whether_account_or_role_exists(): void
    {
        $this->createUser('norole@example.com', null);

        $unknownAccount = $this->postJson('/api/login', [
            'email' => 'unknown@example.com',
            'password' => 'WrongPassword!2026',
        ]);

        $existingAccountWithoutRole = $this->postJson('/api/login', [
            'email' => 'norole@example.com',
            'password' => 'CorrectHorseBatteryStaple!2026',
        ]);

        $unknownAccount->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $existingAccountWithoutRole->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertSame(
            $unknownAccount->json('errors.email.0'),
            $existingAccountWithoutRole->json('errors.email.0')
        );

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'LOGIN_BLOCKED',
            'entity_type' => 'AUTH',
        ]);
    }

    public function test_login_response_contains_only_allowlisted_user_fields(): void
    {
        $this->createUser('staff-login@example.com');

        $response = $this->postJson('/api/login', [
            'email' => 'staff-login@example.com',
            'password' => 'CorrectHorseBatteryStaple!2026',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.email', 'staff-login@example.com')
            ->assertJsonPath('user.role', 'staff')
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.role_id');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'LOGIN_SUCCESS',
            'entity_type' => 'AUTH',
        ]);
    }

    public function test_logout_ends_authenticated_session(): void
    {
        $this->createUser('staff-logout@example.com');

        $this->postJson('/api/login', [
            'email' => 'staff-logout@example.com',
            'password' => 'CorrectHorseBatteryStaple!2026',
        ])->assertOk();

        $this->getJson('/api/me')->assertOk();

        $this->postJson('/api/logout')->assertOk();

        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_login_is_limited_per_account_and_ip(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/login', [
                'email' => 'brute-force@example.com',
                'password' => 'WrongPassword!2026',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/login', [
            'email' => 'brute-force@example.com',
            'password' => 'WrongPassword!2026',
        ])->assertTooManyRequests();
    }

    public function test_login_regenerates_the_session_identifier(): void
    {
        $this->createUser('session-rotation@example.com');

        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $sessionIdBeforeLogin = $this->app['session']->getId();

        $this->postJson('/api/login', [
            'email' => 'session-rotation@example.com',
            'password' => 'CorrectHorseBatteryStaple!2026',
        ])->assertOk();

        $sessionIdAfterLogin = $this->app['session']->getId();

        $this->assertNotSame($sessionIdBeforeLogin, $sessionIdAfterLogin);
    }

    public function test_only_configured_spa_origins_are_treated_as_stateful(): void
    {
        $trustedRequest = Request::create('/api/me', 'GET', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_REFERER' => 'http://localhost:3000/',
        ]);
        $untrustedRequest = Request::create('/api/me', 'GET', [], [], [], [
            'HTTP_ORIGIN' => 'https://attacker.example',
            'HTTP_REFERER' => 'https://attacker.example/',
        ]);

        $this->assertTrue(
            EnsureFrontendRequestsAreStateful::fromFrontend($trustedRequest)
        );
        $this->assertFalse(
            EnsureFrontendRequestsAreStateful::fromFrontend($untrustedRequest)
        );
    }

    public function test_authenticated_api_is_rate_limited_per_user(): void
    {
        $user = $this->createUser('api-rate-limit@example.com');

        for ($attempt = 0; $attempt < 120; $attempt++) {
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/me')
                ->assertOk();
        }

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/me')
            ->assertTooManyRequests();
    }

}
