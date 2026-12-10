<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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

    public function test_legacy_bearer_tokens_expire_after_configured_window(): void
    {
        $user = User::query()
            ->where('email', 'staff@example.test')
            ->firstOrFail();

        $token = $user->createToken('legacy-client');

        $this->withToken($token->plainTextToken)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);

        $this->travel(61)->minutes();

        // Each real HTTP request starts with a fresh auth guard; reset the
        // in-process guard between test requests to avoid a cached user result.
        Auth::forgetGuards();

        $this->withToken($token->plainTextToken)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_session_authentication_remains_valid_beyond_bearer_token_window(): void
    {
        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/login', [
                'email' => 'staff@example.test',
                'password' => 'correct-password',
            ])
            ->assertOk();

        $this->travel(61)->minutes();

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'staff@example.test');
    }


    public function test_bcrypt_login_rejects_password_suffix_after_72_bytes(): void
    {
        $user = User::query()
            ->where('email', 'staff@example.test')
            ->firstOrFail();
        $bcryptPassword = str_repeat('a', 72);

        $user->password = $bcryptPassword;
        $user->save();
        $user->refresh();

        $this->assertSame('bcrypt', Hash::info($user->password)['algoName']);

        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/login', [
                'email' => 'staff@example.test',
                'password' => $bcryptPassword . '-attacker-suffix',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertGuest('web');
    }

    public function test_bcrypt_login_accepts_the_exact_72_byte_password(): void
    {
        $user = User::query()
            ->where('email', 'staff@example.test')
            ->firstOrFail();
        $bcryptPassword = str_repeat('b', 72);

        $user->password = $bcryptPassword;
        $user->save();

        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/login', [
                'email' => 'staff@example.test',
                'password' => $bcryptPassword,
            ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }


    public function test_login_is_rate_limited_after_five_attempts_per_minute(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/login', [
                'email' => 'staff@example.test',
                'password' => 'incorrect-password',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/login', [
            'email' => 'staff@example.test',
            'password' => 'incorrect-password',
        ])->assertTooManyRequests();
    }


    public function test_unknown_email_uses_same_generic_login_validation_response(): void
    {
        $response = $this->postJson('/api/login', [
            'email' => 'unknown@example.test',
            'password' => 'incorrect-password',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Email atau password tidak valid.')
            ->assertJsonValidationErrors('email');

        $this->assertGuest('web');
    }


    public function test_me_returns_only_the_authenticated_users_effective_permission_slugs(): void
    {
        $inventoryPermission = \\App\\Models\\Permission::create([
            'name' => 'Manage Inventory',
            'slug' => 'inventory.manage',
        ]);
        \\App\\Models\\Permission::create([
            'name' => 'Manage Stock',
            'slug' => 'inventory.stock.manage',
        ]);

        $user = User::query()
            ->where('email', 'staff@example.test')
            ->firstOrFail();
        $user->permissions()->attach($inventoryPermission->id);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.role', 'staff')
            ->assertJsonPath('user.permissions', ['inventory.manage'])
            ->assertJsonMissingPath('user.password');
    }

    public function test_me_returns_all_defined_permission_slugs_for_owner_role(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);
        $owner = User::factory()->create([
            'email' => 'owner@example.test',
            'role_id' => $ownerRole->id,
        ]);

        \\App\\Models\\Permission::create([
            'name' => 'Manage Inventory',
            'slug' => 'inventory.manage',
        ]);
        \\App\\Models\\Permission::create([
            'name' => 'Manage Stock',
            'slug' => 'inventory.stock.manage',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.role', 'owner')
            ->assertJsonPath('user.permissions', [
                'inventory.manage',
                'inventory.stock.manage',
            ])
            ->assertJsonMissingPath('user.password');
    }

}
