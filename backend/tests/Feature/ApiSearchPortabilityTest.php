<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiSearchPortabilityTest extends TestCase
{
    use RefreshDatabase;

    private function authenticateWithPermission(string $slug): User
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $user = User::create([
            'name' => 'Search Test Staff',
            'email' => 'search-staff@example.test',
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

    public function test_category_search_is_case_insensitive_and_sqlite_compatible(): void
    {
        $this->authenticateWithPermission('category.manage');

        Category::create([
            'name' => 'Cold Brew',
            'slug' => 'cold-brew',
            'is_active' => true,
        ]);

        $this->getJson('/api/owner/categories?search=COLD')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Cold Brew');
    }

    public function test_product_management_search_is_case_insensitive_and_sqlite_compatible(): void
    {
        $this->authenticateWithPermission('product.view');

        $category = Category::create([
            'name' => 'Tea',
            'slug' => 'tea',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Jasmine Tea',
            'slug' => 'jasmine-tea',
            'sku' => 'TEA-JAS-01',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 16000,
            'is_active' => true,
        ]);

        $this->getJson('/api/owner/products?search=tea-jas')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Jasmine Tea');
    }

    public function test_transaction_search_is_case_insensitive_and_sqlite_compatible(): void
    {
        $user = $this->authenticateWithPermission('transaction.view');

        Transaction::create([
            'invoice_number' => 'INV-PORTABLE-001',
            'user_id' => $user->id,
            'customer_name' => 'Rafi Customer',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 25000,
            'discount' => 0,
            'total' => 25000,
        ]);

        $this->getJson('/api/transactions?search=RAFI')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.customer_name', 'Rafi Customer');
    }
    public function test_transaction_filter_uses_the_active_preparing_status_and_rejects_legacy_processing(): void
    {
        $user = $this->authenticateWithPermission('transaction.view');

        Transaction::create([
            'invoice_number' => 'INV-PREPARING-FILTER-001',
            'user_id' => $user->id,
            'customer_name' => 'Preparing Status Customer',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'PREPARING',
            'payment_status' => 'UNPAID',
            'subtotal' => 25000,
            'discount' => 0,
            'total' => 25000,
        ]);

        $this->getJson('/api/transactions?order_status=PREPARING')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.order_status', 'PREPARING');

        $this->getJson('/api/transactions?order_status=PROCESSING')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');
    }

    public function test_transaction_filters_reject_unknown_values_and_unbounded_pagination(): void
    {
        $this->authenticateWithPermission('transaction.view');

        $this->getJson('/api/transactions?order_status=ROOT')
            ->assertUnprocessable();

        $this->getJson('/api/transactions?payment_status=REFUNDED')
            ->assertUnprocessable();

        $this->getJson('/api/transactions?per_page=101')
            ->assertUnprocessable();

        $this->getJson('/api/transactions?search=' . str_repeat('x', 101))
            ->assertUnprocessable();
    }

}
