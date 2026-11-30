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
        $email = trim((string) config('app.owner_bootstrap.email', ''));
        $password = (string) config('app.owner_bootstrap.password', '');
        $name = trim((string) config('app.owner_bootstrap.name', 'Owner LABOR_STATION'));

        if (
            $email === '' ||
            filter_var($email, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw new RuntimeException(
                'Set a valid OWNER_EMAIL before running OwnerSeeder.'
            );
        }

        if (strlen($password) < 16) {
            throw new RuntimeException(
                'OWNER_PASSWORD must contain at least 16 characters before running OwnerSeeder.'
            );
        }

        if ($name === '') {
            throw new RuntimeException(
                'OWNER_NAME must not be empty before running OwnerSeeder.'
            );
        }

        $ownerRole = Role::query()
            ->where('slug', 'owner')
            ->first();

        if (!$ownerRole) {
            throw new RuntimeException(
                'The owner role is missing. Run RoleSeeder before OwnerSeeder.'
            );
        }

        $existingUser = User::query()
            ->where('email', $email)
            ->first();

        if ($existingUser) {
            if ((int) $existingUser->role_id !== (int) $ownerRole->id) {
                throw new RuntimeException(
                    'OWNER_EMAIL is already assigned to a non-owner account; refusing to change its role.'
                );
            }

            // Never reset an existing owner's password during database seeding.
            return;
        }

        // User's hashed password cast hashes the supplied plaintext value.
        User::create([
            'name' => $name,
            'email' => $email,
            'role_id' => $ownerRole->id,
            'password' => $password,
        ]);
    }
}
