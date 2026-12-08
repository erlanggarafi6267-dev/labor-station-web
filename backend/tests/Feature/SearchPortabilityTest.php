<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchPortabilityTest extends TestCase
{
    use RefreshDatabase;


    public function test_empty_category_update_is_rejected_without_audit_mutation(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);
        $owner = User::factory()->create([
            'role_id' => $ownerRole->id,
        ]);
        $category = Category::create([
            'name' => 'Tea',
            'slug' => 'tea',
            'is_active' => true,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/owner/categories/' . $category->id, [])
            ->assertUnprocessable();

        $this->assertSame('Tea', $category->fresh()->name);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_case_insensitive_search_endpoints_work_with_sqlite(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);
        $owner = User::factory()->create([
            'role_id' => $ownerRole->id,
        ]);
        $this->actingAs($owner, 'sanctum');

        $category = Category::create([
            'name' => 'Coffee Beans',
            'slug' => 'coffee-beans',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Arabica Espresso',
            'slug' => 'arabica-espresso',
            'sku' => 'ARABICA-01',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 25000,
            'is_active' => true,
        ]);

        $expenseCategory = ExpenseCategory::create([
            'name' => 'Operations',
            'slug' => 'operations',
            'is_active' => true,
        ]);
        Expense::create([
            'expense_category_id' => $expenseCategory->id,
            'user_id' => $owner->id,
            'description' => 'Monthly Coffee Supply',
            'amount' => 100000,
            'expense_date' => '2026-12-08',
            'notes' => 'Supplier invoice',
        ]);

        $ingredient = Ingredient::create([
            'name' => 'Arabica Coffee',
            'unit' => 'gram',
            'current_stock' => '500.000',
            'minimum_stock' => '50.000',
            'is_active' => true,
        ]);
        StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $owner->id,
            'type' => 'IN',
            'quantity' => '100.000',
            'stock_before' => '400.000',
            'stock_after' => '500.000',
            'reason' => 'Initial supplier delivery',
            'movement_at' => now(),
        ]);

        $this->getJson('/api/owner/categories?search=coffee%20beans')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $category->id);

        $this->getJson('/api/expenses?search=monthly%20coffee')
            ->assertOk()
            ->assertJsonPath('data.data.0.description', 'Monthly Coffee Supply');

        $this->getJson('/api/inventory?search=arabica%20coffee')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $ingredient->id);

        $this->getJson('/api/inventory/movements?search=arabica%20coffee')
            ->assertOk()
            ->assertJsonPath('data.data.0.ingredient.id', $ingredient->id);

        $this->getJson('/api/products?sales_channel=OFFLINE&search=arabica%20espresso')
            ->assertOk()
            ->assertJsonPath('data.products.0.id', $product->id);

        $this->getJson('/api/owner/products?search=arabica%20espresso')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $product->id);
    }
}
