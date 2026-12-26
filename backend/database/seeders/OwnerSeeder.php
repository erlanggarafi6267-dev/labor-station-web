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
        $name = config('services.owner_seed.name');
        $email = config('services.owner_seed.email');
        $password = config('services.owner_seed.password');

        $name = is_string($name) ? trim($name) : $name;
        $email = is_string($email) ? strtolower(trim($email)) : $email;

        if (
            !is_string($name) || $name === '' || strlen($name) > 255
            || !is_string($email) || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || !is_string($password) || strlen($password) < 16 || strlen($password) > 72
        ) {
            throw new RuntimeException(
                'Owner seeding requires OWNER_SEED_NAME, a valid OWNER_SEED_EMAIL, and OWNER_SEED_PASSWORD between 16 and 72 bytes.'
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
            'name' => $name,
            'email' => $email,
            'role_id' => $ownerRole->id,
            // The User model's hashed cast hashes this value.
            'password' => $password,
        ]);
    }
}
