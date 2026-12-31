<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CatalogExpenseFilteringTest extends TestCase
{
    use RefreshDatabase;

    private function authenticateWithPermission(string $slug): User
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Filter Test Staff',
            'email' => 'filter-staff@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);

        $permission = Permission::create([
            'name' => $slug,
            'slug' => $slug,
        ]);

        $user->permissions()->attach($permission->id, [
            'granted_by' => $user->id,
        ]);

        Sanctum::actingAs($user);

        return $user;
    }

    public function test_product_catalog_search_is_case_insensitive_and_sqlite_compatible(): void
    {
        $this->authenticateWithPermission('product.view');

        $category = Category::create([
            'name' => 'Coffee',
            'slug' => 'coffee',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Americano Signature',
            'slug' => 'americano-signature',
            'sku' => 'AMER-001',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 22000,
            'is_active' => true,
        ]);

        $this->getJson('/api/products?sales_channel=OFFLINE&search=AMER')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.products.0.name', 'Americano Signature');
    }

    public function test_expense_search_is_case_insensitive_and_end_date_can_be_used_alone(): void
    {
        $user = $this->authenticateWithPermission('expense.view');

        $category = ExpenseCategory::create([
            'name' => 'Ingredients',
            'slug' => 'ingredients',
            'is_active' => true,
        ]);

        Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $user->id,
            'description' => 'Fresh Coffee Beans',
            'amount' => 75000,
            'expense_date' => now()->toDateString(),
            'notes' => 'Weekly stock purchase',
        ]);

        $this->getJson('/api/expenses?date_to=' . now()->toDateString() . '&search=COFFEE')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.description', 'Fresh Coffee Beans');
    }
}
