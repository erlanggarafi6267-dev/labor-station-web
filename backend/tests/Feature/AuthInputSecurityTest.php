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
