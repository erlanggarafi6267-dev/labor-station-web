<?php

namespace Database\\Seeders;

use Illuminate\\Database\\Console\\Seeds\\WithoutModelEvents;
use Illuminate\\Database\\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Production-safe by default: account creation is an explicit operation.
     * Run OwnerSeeder deliberately with one-time bootstrap secrets instead
     * of creating a shared demo account during routine database seeding.
     */
    public function run(): void
    {
        // Intentionally no demo users or default credentials.
    }
}
