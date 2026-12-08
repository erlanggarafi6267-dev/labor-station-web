<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed only baseline authorization data and the initial owner account.
     * Catalog and operational seeders remain opt-in to avoid overwriting live data.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            PermissionSeeder::class,
            OwnerSeeder::class,
        ]);
    }
}
