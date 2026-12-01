<?php

namespace Database\\Seeders;

use App\\Models\\Role;
use App\\Models\\User;
use Illuminate\\Database\\Seeder;
use RuntimeException;

class OwnerSeeder extends Seeder
{
    public function run(): void
    {
        $name = config('services.owner_seed.name');
        $email = config('services.owner_seed.email');
        $password = config('services.owner_seed.password');

        if (
            !is_string($name) || trim($name) === ''
            || !is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || !is_string($password) || strlen($password) < 16
        ) {
            throw new RuntimeException(
                'Owner seeding requires OWNER_SEED_NAME, a valid OWNER_SEED_EMAIL, and OWNER_SEED_PASSWORD of at least 16 characters.'
            );
        }

        $existingOwner = User::query()
            ->where('email', $email)
            ->with('role')
            ->first();

        if ($existingOwner) {
            if ($existingOwner->role?->slug !== 'owner') {
                throw new RuntimeException(
                    'OWNER_SEED_EMAIL is already assigned to a non-owner account. No account changes were made.'
                );
            }

            // Never reset an existing owner's password during routine seeding.
            return;
        }

        $ownerRole = Role::query()
            ->where('slug', 'owner')
            ->firstOrFail();

        User::create([
            'name' => trim($name),
            'email' => strtolower(trim($email)),
            'role_id' => $ownerRole->id,
            // The User model's hashed cast hashes this value.
            'password' => $password,
        ]);
    }
}
