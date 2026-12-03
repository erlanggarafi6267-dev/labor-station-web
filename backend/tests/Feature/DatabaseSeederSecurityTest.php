<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_database_seeder_does_not_create_demo_accounts(): void
    {
        (new DatabaseSeeder())->run();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseMissing('users', [
            'email' => 'test@example.com',
        ]);
    }
}
