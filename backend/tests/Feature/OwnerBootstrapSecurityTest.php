<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\OwnerSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class OwnerBootstrapSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_creates_owner_roles_and_permissions_from_configured_secrets(): void
    {
        config([
            'app.owner_seed.email' => 'owner-bootstrap@example.test',
            'app.owner_seed.name' => 'Initial Owner',
            'app.owner_seed.password' => 'UniqueBootstrapPassphrase2026!',
        ]);

        $this->seed(DatabaseSeeder::class);

        $ownerRole = Role::query()
            ->where('slug', 'owner')
            ->firstOrFail();

        $owner = User::query()
            ->where('email', 'owner-bootstrap@example.test')
            ->firstOrFail();

        $this->assertSame($ownerRole->id, $owner->role_id);
        $this->assertTrue(Hash::check('UniqueBootstrapPassphrase2026!', $owner->password));
        $this->assertDatabaseHas('permissions', [
            'slug' => 'transaction.manual_item.create',
        ]);
    }

    public function test_owner_seeder_requires_a_configured_password_for_a_new_owner(): void
    {
        $this->seed(RoleSeeder::class);

        config([
            'app.owner_seed.email' => 'owner-bootstrap@example.test',
            'app.owner_seed.name' => 'Initial Owner',
            'app.owner_seed.password' => null,
        ]);

        $this->expectException(RuntimeException::class);
        $this->seed(OwnerSeeder::class);
    }

    public function test_reseeding_does_not_reset_existing_owner_password(): void
    {
        $this->seed(RoleSeeder::class);

        config([
            'app.owner_seed.email' => 'owner-bootstrap@example.test',
            'app.owner_seed.name' => 'Initial Owner',
            'app.owner_seed.password' => 'UniqueBootstrapPassphrase2026!',
        ]);

        $this->seed(OwnerSeeder::class);

        $owner = User::query()
            ->where('email', 'owner-bootstrap@example.test')
            ->firstOrFail();

        $replacementPassword = 'ChangedOwnerPassphrase2026!';
        $owner->update(['password' => $replacementPassword]);

        config(['app.owner_seed.password' => null]);
        $this->seed(OwnerSeeder::class);

        $this->assertTrue(
            Hash::check($replacementPassword, $owner->fresh()->password)
        );
    }

    public function test_owner_seeder_never_promotes_an_existing_non_owner_account(): void
    {
        $this->seed(RoleSeeder::class);

        $staffRole = Role::query()
            ->where('slug', 'staff')
            ->firstOrFail();

        $staff = User::factory()->create([
            'email' => 'existing-staff@example.test',
            'role_id' => $staffRole->id,
        ]);

        config([
            'app.owner_seed.email' => 'existing-staff@example.test',
            'app.owner_seed.name' => 'Initial Owner',
            'app.owner_seed.password' => 'UniqueBootstrapPassphrase2026!',
        ]);

        try {
            $this->seed(OwnerSeeder::class);
            $this->fail('The seeder should reject an email already owned by a non-owner account.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('non-owner account', $exception->getMessage());
        }

        $this->assertSame($staffRole->id, $staff->fresh()->role_id);
    }
}
