<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_creates_only_canonical_roles_and_permissions(): void
    {
        (new DatabaseSeeder())->run();

        $this->assertDatabaseHas('roles', ['slug' => 'owner']);
        $this->assertDatabaseHas('roles', ['slug' => 'admin']);
        $this->assertDatabaseHas('roles', ['slug' => 'staff']);
        $this->assertDatabaseHas('permissions', ['slug' => 'transaction.view']);

        $this->assertSame(0, User::query()->count());
        $this->assertDatabaseMissing('users', [
            'email' => 'test@example.com',
        ]);
    }
}
