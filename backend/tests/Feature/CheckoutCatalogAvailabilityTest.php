<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckoutCatalogAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private function authenticateOwner(): void
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $user = User::create([
            'name' => 'Checkout Owner',
            'email' => 'checkout-owner@example.test',
            'password' => 'Strong-Checkout-Password-2026!',
            'role_id' => $role->id,
        ]);

        Sanctum::actingAs($user);
    }

    private function createCatalogProduct(bool $categoryActive, string $offlineStatus): Product
    {
        $category = Category::create([
            'name' => 'Checkout Category',
            'slug' => 'checkout-category',
            'is_active' => $categoryActive,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Checkout Product',
            'slug' => 'checkout-product',
            'sku' => 'CHECKOUT-001',
            'is_active' => true,
            'offline_status' => $offlineStatus,
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 12000,
            'is_active' => true,
        ]);

        return $product;
    }

    private function checkout(Product $product)
    {
        return $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'items' => [
                [
                    'item_type' => 'CATALOG',
                    'product_id' => $product->id,
                    'quantity' => 1,
                ],
            ],
        ]);
    }

    public function test_checkout_rejects_product_from_inactive_category_even_if_price_is_active(): void
    {
        $this->authenticateOwner();
        $product = $this->createCatalogProduct(false, 'AVAILABLE');

        $this->checkout($product)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.product_id');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'TRANSACTION_CREATED',
        ]);
    }

    public function test_checkout_rejects_product_unavailable_for_requested_sales_channel(): void
    {
        $this->authenticateOwner();
        $product = $this->createCatalogProduct(true, 'UNAVAILABLE');

        $this->checkout($product)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.product_id');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'TRANSACTION_CREATED',
        ]);
    }
}
