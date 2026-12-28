<?php

namespace Tests\Feature;

use App\Models\ExpenseCategory;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseCategoryAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_controller_denies_category_read_without_persisted_permission(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $staff = User::factory()->create(['role_id' => $role->id]);

        ExpenseCategory::create([
            'name' => 'Internal Category',
            'slug' => 'internal-category',
            'is_active' => true,
        ]);

        $this->withoutMiddleware(\App\Http\Middleware\EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/expense-categories')
            ->assertForbidden();
    }

    public function test_user_with_expense_view_can_read_active_categories(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $staff = User::factory()->create(['role_id' => $role->id]);
        $permission = Permission::create(['name' => 'View Expense', 'slug' => 'expense.view']);
        $staff->permissions()->attach($permission->id);

        ExpenseCategory::create([
            'name' => 'Operational',
            'slug' => 'operational',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/expense-categories')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Operational');
    }
}
