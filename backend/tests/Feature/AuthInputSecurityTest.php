<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthInputSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        User::factory()->create([
            'email' => 'staff@example.test',
            'password' => 'correct-password',
            'role_id' => $role->id,
        ]);
    }

    public function test_successful_login_uses_session_without_issuing_personal_access_token(): void
    {
        $user = User::query()
            ->where('email', 'staff@example.test')
            ->firstOrFail();

        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/login', [
                'email' => 'staff@example.test',
                'password' => 'correct-password',
            ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonMissingPath('token');

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_logout_invalidates_the_authenticated_session(): void
    {
        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/login', [
                'email' => 'staff@example.test',
                'password' => 'correct-password',
            ])->assertOk();

        $this->postJson('/api/logout')
            ->assertOk();

        $this->assertGuest('web');
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => User::query()->where('email', 'staff@example.test')->value('id'),
            'action' => 'LOGOUT',
            'entity_type' => 'AUTH',
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_rejects_email_longer_than_rfc_email_limit(): void
    {
        $this->postJson('/api/login', [
            'email' => str_repeat('a', 245) . '@example.test',
            'password' => 'correct-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_login_rejects_oversized_password_before_hash_verification(): void
    {
        $this->postJson('/api/login', [
            'email' => 'staff@example.test',
            'password' => str_repeat('a', 1025),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }
}
