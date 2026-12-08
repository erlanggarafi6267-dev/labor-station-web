<?php

namespace Tests\Feature;

use App\Models\ExpenseCategory;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseCategoryReadTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(
        string $email,
        bool $canView = true
    ): User {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Expense Category User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        if ($canView) {
            $permission = Permission::firstOrCreate(
                ['slug' => 'expense.view'],
                ['name' => 'Melihat Pengeluaran']
            );

            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    public function test_staff_with_expense_view_permission_only_receives_active_categories(): void
    {
        $staff = $this->createStaff(
            'expense-category-view@example.com'
        );

        ExpenseCategory::create([
            'name' => 'Bahan Baku',
            'slug' => 'bahan-baku-test',
            'description' => 'Pembelian bahan.',
            'is_active' => true,
        ]);

        ExpenseCategory::create([
            'name' => 'Kategori Nonaktif',
            'slug' => 'kategori-nonaktif-test',
            'description' => 'Tidak dapat dipilih.',
            'is_active' => false,
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/expense-categories');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Bahan Baku')
            ->assertJsonMissing(['name' => 'Kategori Nonaktif']);
    }

    public function test_staff_without_expense_view_permission_cannot_list_categories(): void
    {
        $staff = $this->createStaff(
            'expense-category-no-view@example.com',
            false
        );

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/expense-categories')
            ->assertForbidden();
    }

    public function test_guest_cannot_list_expense_categories(): void
    {
        $this->getJson('/api/expense-categories')
            ->assertUnauthorized();
    }

    public function test_controller_rechecks_expense_view_permission_when_middleware_is_bypassed(): void
    {
        $staff = $this->createStaff(
            'expense-category-controller-denied@example.com',
            false
        );

        ExpenseCategory::create([
            'name' => 'Private Category',
            'slug' => 'private-category-controller-test',
            'description' => 'Must not be exposed.',
            'is_active' => true,
        ]);

        $this->withoutMiddleware(\\App\\Http\\Middleware\\EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/expense-categories')
            ->assertForbidden();
    }

}

