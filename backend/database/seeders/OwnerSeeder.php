<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class OwnerSeeder extends Seeder
{
    public function run(): void
    {
        $email = trim((string) config('app.owner_seed.email', ''));
        $name = trim((string) config('app.owner_seed.name', 'Owner LABOR_STATION'));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('OWNER_SEED_EMAIL must contain a valid email address.');
        }

        if ($name === '' || strlen($name) > 255) {
            throw new RuntimeException('OWNER_SEED_NAME must contain between 1 and 255 characters.');
        }

        $ownerRole = Role::query()
            ->where('slug', 'owner')
            ->first();

        if (!$ownerRole) {
            throw new RuntimeException('Owner role is missing. Run RoleSeeder before OwnerSeeder.');
        }

        $existingOwner = User::query()
            ->where('email', $email)
            ->first();

        if ($existingOwner) {
            if ((int) $existingOwner->role_id !== (int) $ownerRole->id) {
                throw new RuntimeException('OWNER_SEED_EMAIL is already assigned to a non-owner account.');
            }

            // Never overwrite an existing owner password during repeated seeding.
            return;
        }

        $password = config('app.owner_seed.password');

        if (!is_string($password) || strlen($password) < 20 || strlen($password) > 72) {
            throw new RuntimeException('OWNER_SEED_PASSWORD must contain between 20 and 72 bytes before creating the initial owner.');
        }

        User::create([
            'name' => $name,
            'email' => $email,
            'role_id' => $ownerRole->id,
            'password' => $password,
        ]);
    }
}
