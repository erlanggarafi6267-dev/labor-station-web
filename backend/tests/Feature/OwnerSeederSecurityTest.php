<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\OwnerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class OwnerSeederSecurityTest extends TestCase
{
    use RefreshDatabase;

    private array $originalOwnerConfig = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalOwnerConfig = config('app.owner_bootstrap', []);
    }

    protected function tearDown(): void
    {
        config()->set('app.owner_bootstrap', $this->originalOwnerConfig);

        parent::tearDown();
    }

    private function setOwnerConfig(
        string $name,
        string $email,
        string $password
    ): void {
        config()->set('app.owner_bootstrap', [
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ]);
    }

    public function test_owner_seeder_refuses_to_run_without_explicit_credentials(): void
    {
        $this->setOwnerConfig('', '', '');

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
