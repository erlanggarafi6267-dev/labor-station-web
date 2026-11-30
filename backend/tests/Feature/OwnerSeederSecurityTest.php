<?php

namespace Tests\\Feature;

use App\\Models\\Role;
use App\\Models\\User;
use Database\\Seeders\\OwnerSeeder;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Hash;
use RuntimeException;
use Tests\\TestCase;

class OwnerSeederSecurityTest extends TestCase
{
    use RefreshDatabase;

    private array $originalEnvironment = [];

    protected function tearDown(): void
    {
        foreach (['OWNER_NAME', 'OWNER_EMAIL', 'OWNER_PASSWORD'] as $key) {
            $original = $this->originalEnvironment[$key] ?? null;

            if ($original === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
                continue;
            }

            putenv($key . '=' . $original);
            $_ENV[$key] = $original;
            $_SERVER[$key] = $original;
        }

        parent::tearDown();
    }

    private function setOwnerEnvironment(
        string $name,
        string $email,
        string $password
    ): void {
        foreach ([
            'OWNER_NAME' => $name,
            'OWNER_EMAIL' => $email,
            'OWNER_PASSWORD' => $password,
        ] as $key => $value) {
            if (!array_key_exists($key, $this->originalEnvironment)) {
                $existing = getenv($key);
                $this->originalEnvironment[$key] =
                    $existing === false ? null : $existing;
            }

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    public function test_owner_seeder_refuses_to_run_without_explicit_credentials(): void
    {
        $this->setOwnerEnvironment('', '', '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Set a valid OWNER_EMAIL');

        (new OwnerSeeder())->run();
    }

    public function test_owner_seeder_creates_owner_with_configured_hashed_password(): void
    {
        Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $this->setOwnerEnvironment(
            'Initial Owner',
            'initial-owner@example.com',
            'A-Unique-Owner-Password-2026!'
        );

        (new OwnerSeeder())->run();

        $owner = User::query()
            ->where('email', 'initial-owner@example.com')
            ->firstOrFail();

        $this->assertSame('Initial Owner', $owner->name);
        $this->assertSame('owner', $owner->role->slug);
        $this->assertTrue(
            Hash::check('A-Unique-Owner-Password-2026!', $owner->password)
        );
        $this->assertFalse(
            Hash::check('A-Unique-Owner-Password-2026!', 'A-Unique-Owner-Password-2026!')
        );
    }

    public function test_owner_seeder_does_not_reset_existing_owner_password(): void
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $existing = User::create([
            'name' => 'Existing Owner',
            'email' => 'existing-owner@example.com',
            'password' => 'Existing-Owner-Password-2026!',
            'role_id' => $role->id,
        ]);

        $this->setOwnerEnvironment(
            'Replacement Name',
            'existing-owner@example.com',
            'Different-Owner-Password-2026!'
        );

        (new OwnerSeeder())->run();

        $existing->refresh();

        $this->assertSame('Existing Owner', $existing->name);
        $this->assertTrue(
            Hash::check('Existing-Owner-Password-2026!', $existing->password)
        );
        $this->assertFalse(
            Hash::check('Different-Owner-Password-2026!', $existing->password)
        );
        $this->assertDatabaseCount('users', 1);
    }

    public function test_owner_seeder_refuses_to_promote_existing_non_owner_account(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);
        $staffRole = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        User::create([
            'name' => 'Existing Staff',
            'email' => 'existing-staff@example.com',
            'password' => 'Existing-Staff-Password-2026!',
            'role_id' => $staffRole->id,
        ]);

        $this->setOwnerEnvironment(
            'Existing Staff',
            'existing-staff@example.com',
            'New-Owner-Password-2026!'
        );

        try {
            (new OwnerSeeder())->run();
            $this->fail('Expected OwnerSeeder to refuse a non-owner account.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'refusing to change its role',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('users', [
            'email' => 'existing-staff@example.com',
            'role_id' => $staffRole->id,
        ]);
        $this->assertNotNull($ownerRole->id);
    }
}
