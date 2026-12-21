<?php

namespace Tests\\Feature;

use App\\Models\\ExpenseCategory;
use App\\Models\\Permission;
use App\\Models\\Role;
use App\\Models\\User;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Laravel\\Sanctum\\Sanctum;
use Tests\\TestCase;

class ExpenseCategoryAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_expense_view_permission_can_read_active_categories_only(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $user = User::create([
            'name' => 'Expense Reader',
            'email' => 'expense-reader@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);
        $permission = Permission::create(['name' => 'View expenses', 'slug' => 'expense.view']);
        $user->permissions()->attach($permission->id, ['granted_by' => $user->id]);

        ExpenseCategory::create(['name' => 'Bahan Baku', 'slug' => 'bahan-baku', 'is_active' => true]);
        ExpenseCategory::create(['name' => 'Archived', 'slug' => 'archived', 'is_active' => false]);

        Sanctum::actingAs($user);

        $this->getJson('/api/expense-categories')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Bahan Baku')
            ->assertJsonMissingPath('data.0.description');
    }

    public function test_user_without_expense_view_permission_cannot_read_categories(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $user = User::create([
            'name' => 'No Expense Access',
            'email' => 'no-expense-access@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);

        ExpenseCategory::create(['name' => 'Bahan Baku', 'slug' => 'bahan-baku', 'is_active' => true]);

        Sanctum::actingAs($user);

        $this->getJson('/api/expense-categories')->assertForbidden();
    }

    public function test_me_returns_only_the_authenticated_users_permission_slugs(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $user = User::create([
            'name' => 'Own Permission User',
            'email' => 'own-permission@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);
        $permission = Permission::create(['name' => 'Create expense', 'slug' => 'expense.create']);
        $user->permissions()->attach($permission->id, ['granted_by' => $user->id]);

        Sanctum::actingAs($user);

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.permissions.0', 'expense.create')
            ->assertJsonMissingPath('user.password');
    }
}
