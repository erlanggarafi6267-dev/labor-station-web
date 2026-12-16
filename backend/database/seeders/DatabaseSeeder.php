<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed only canonical authorization reference data.
     *
     * Never create a demo/test user or a known-password account here.
     * Bootstrap the first Owner separately through OwnerSeeder using
     * deployment secrets, then remove the bootstrap secret from runtime.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            PermissionSeeder::class,
        ]);
    }
}
