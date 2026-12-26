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

    private function configureOwnerSeed(
        string $email = 'bootstrap-owner@example.test',
        string $password = 'A-Strong-Owner-Secret-2026!'
    ): void {
        config([
            'services.owner_seed.name' => 'Bootstrap Owner',
            'services.owner_seed.email' => $email,
            'services.owner_seed.password' => $password,
        ]);
    }

    public function test_owner_seeder_requires_explicit_credentials(): void
    {
        config([
            'services.owner_seed.name' => null,
            'services.owner_seed.email' => null,
            'services.owner_seed.password' => null,
        ]);

        $this->expectException(RuntimeException::class);

        (new OwnerSeeder())->run();
    }

    public function test_owner_seeder_creates_owner_with_configured_password(): void
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $this->configureOwnerSeed();

        (new OwnerSeeder())->run();

        $owner = User::query()
            ->where('email', 'bootstrap-owner@example.test')
            ->firstOrFail();

        $this->assertSame($role->id, $owner->role_id);
        $this->assertTrue(
            Hash::check('A-Strong-Owner-Secret-2026!', $owner->password)
        );
    }

    public function test_reseeding_never_resets_existing_owner_password(): void
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Existing Owner',
            'email' => 'bootstrap-owner@example.test',
            'password' => 'Existing-Owner-Secret-2026!',
            'role_id' => $role->id,
        ]);

        $originalHash = $owner->password;
        $this->configureOwnerSeed(
            'BOOTSTRAP-OWNER@EXAMPLE.TEST',
            'Different-Configured-Secret-2026!'
        );

        (new OwnerSeeder())->run();

        $this->assertSame(
            $originalHash,
            $owner->fresh()->password
        );
    }

    public function test_owner_seeder_refuses_to_promote_existing_non_owner_account(): void
    {
        $staffRole = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $staff = User::create([
            'name' => 'Existing Staff',
            'email' => 'bootstrap-owner@example.test',
            'password' => 'Existing-Staff-Secret-2026!',
            'role_id' => $staffRole->id,
        ]);

        Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $this->configureOwnerSeed();

        try {
            (new OwnerSeeder())->run();
            $this->fail('Expected seeder to refuse an existing non-owner email.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'already assigned to a non-owner',
                $exception->getMessage()
            );
        }

        $this->assertSame($staffRole->id, $staff->fresh()->role_id);
    }

    public function test_owner_seeder_rejects_short_passwords(): void
    {
        Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $this->configureOwnerSeed(
            'bootstrap-owner@example.test',
            'short'
        );

        $this->expectException(RuntimeException::class);

        (new OwnerSeeder())->run();
    }

    public function test_owner_seeder_rejects_names_exceeding_database_limit(): void
    {
        config([
            'services.owner_seed.name' => str_repeat('A', 256),
            'services.owner_seed.email' => 'bootstrap-owner@example.test',
            'services.owner_seed.password' => 'A-Strong-Owner-Secret-2026!',
        ]);

        $this->expectException(RuntimeException::class);

        (new OwnerSeeder())->run();
    }

    public function test_owner_seeder_rejects_passwords_over_bcrypt_byte_limit(): void
    {
        $this->configureOwnerSeed(
            'bootstrap-owner@example.test',
            str_repeat('A', 73)
        );

        $this->expectException(RuntimeException::class);

        (new OwnerSeeder())->run();
    }

}
