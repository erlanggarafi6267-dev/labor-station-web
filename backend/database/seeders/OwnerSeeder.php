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
        $name = config('owner.name');
        $email = config('owner.email');
        $password = config('owner.password');

        $name = is_string($name) ? trim($name) : $name;
        $email = is_string($email) ? mb_strtolower(trim($email)) : $email;

        if (
            !is_string($name) || $name === '' || mb_strlen($name) > 255
            || !is_string($email) || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || !is_string($password) || strlen($password) < 16 || strlen($password) > 72
        ) {
            throw new RuntimeException(
                'Owner seeding requires OWNER_NAME, a valid OWNER_EMAIL, and OWNER_PASSWORD between 16 and 72 bytes.'
            );
        }

        $existingOwner = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->with('role')
            ->first();

        if ($existingOwner) {
            if ($existingOwner->role?->slug !== 'owner') {
                throw new RuntimeException(
                    'OWNER_EMAIL is already assigned to a non-owner account. No account changes were made.'
                );
            }

            // Never reset an existing owner's password during routine seeding.
            return;
        }

        $ownerRole = Role::query()
            ->where('slug', 'owner')
            ->firstOrFail();

        // User::password uses Laravel's hashed cast.
        User::create([
            'name' => $name,
            'email' => $email,
            'role_id' => $ownerRole->id,
            'password' => $password,
        ]);
    }
}
