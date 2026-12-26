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
    public function test_checkout_accepts_active_product_with_active_category_and_channel_price(): void
    {
        $this->authenticateOwner();
        $product = $this->createCatalogProduct(true, 'AVAILABLE');

        $this->checkout($product)
            ->assertCreated()
            ->assertJsonPath('data.total', 12000)
            ->assertJsonPath('data.items.0.product_id', $product->id)
            ->assertJsonPath('data.items.0.quantity', 1)
            ->assertJsonPath('data.items.0.unit_price', 12000);

        $this->assertDatabaseHas('transactions', [
            'sales_channel' => 'OFFLINE',
            'subtotal' => 12000,
            'total' => 12000,
            'payment_status' => 'UNPAID',
        ]);
        $this->assertDatabaseHas('transaction_items', [
            'product_id' => $product->id,
            'product_name_snapshot' => 'Checkout Product',
            'unit_price' => 12000,
            'quantity' => 1,
            'subtotal' => 12000,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'TRANSACTION_CREATED',
            'entity_type' => 'TRANSACTION',
        ]);
    }


    public function test_catalog_is_paginated_and_excludes_products_without_active_channel_prices(): void
    {
        $this->authenticateOwner();

        $category = Category::create([
            'name' => 'Paged Catalog Category',
            'slug' => 'paged-catalog-category',
            'is_active' => true,
        ]);

        for ($index = 1; $index <= 105; $index++) {
            $product = Product::create([
                'category_id' => $category->id,
                'name' => sprintf('Catalog Product %03d', $index),
                'slug' => sprintf('catalog-product-%03d', $index),
                'is_active' => true,
                'offline_status' => 'AVAILABLE',
                'grabfood_status' => 'UNAVAILABLE',
            ]);

            ProductPrice::create([
                'product_id' => $product->id,
                'sales_channel' => 'OFFLINE',
                'price' => 10000 + $index,
                'is_active' => true,
            ]);
        }

        // Available status alone is insufficient without an active channel price.
        Product::create([
            'category_id' => $category->id,
            'name' => 'Catalog Product Without Price',
            'slug' => 'catalog-product-without-price',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        $this->getJson('/api/products?sales_channel=OFFLINE&per_page=100')
            ->assertOk()
            ->assertJsonPath('data.total', 105)
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.per_page', 100)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonCount(100, 'data.products');

        $this->getJson('/api/products?sales_channel=OFFLINE&per_page=100&page=2')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonCount(5, 'data.products');
    }

    public function test_catalog_rejects_page_sizes_above_hard_limit(): void
    {
        $this->authenticateOwner();

        $this->getJson('/api/products?sales_channel=OFFLINE&per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    }


    public function test_catalog_search_and_category_filters_are_applied_before_pagination(): void
    {
        $this->authenticateOwner();

        $targetCategory = Category::create([
            'name' => 'Catalog Search Target',
            'slug' => 'catalog-search-target',
            'is_active' => true,
        ]);
        $otherCategory = Category::create([
            'name' => 'Catalog Search Other',
            'slug' => 'catalog-search-other',
            'is_active' => true,
        ]);

        $targetProduct = Product::create([
            'category_id' => $targetCategory->id,
            'name' => 'Oat Latte',
            'slug' => 'oat-latte-search-target',
            'sku' => 'LATTE-SEARCH-001',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);
        ProductPrice::create([
            'product_id' => $targetProduct->id,
            'sales_channel' => 'OFFLINE',
            'price' => 22000,
            'is_active' => true,
        ]);

        $sameNameOtherCategory = Product::create([
            'category_id' => $otherCategory->id,
            'name' => 'Oat Latte',
            'slug' => 'oat-latte-other-category',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);
        ProductPrice::create([
            'product_id' => $sameNameOtherCategory->id,
            'sales_channel' => 'OFFLINE',
            'price' => 22000,
            'is_active' => true,
        ]);

        $otherNameSameCategory = Product::create([
            'category_id' => $targetCategory->id,
            'name' => 'Espresso',
            'slug' => 'espresso-search-other',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);
        ProductPrice::create([
            'product_id' => $otherNameSameCategory->id,
            'sales_channel' => 'OFFLINE',
            'price' => 16000,
            'is_active' => true,
        ]);

        $this->getJson(
            '/api/products?sales_channel=OFFLINE&search=latte&category_id='
            . $targetCategory->id . '&per_page=1'
        )
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.pagination.last_page', 1)
            ->assertJsonPath('data.products.0.id', $targetProduct->id)
            ->assertJsonPath('data.products.0.name', 'Oat Latte');
    }


    public function test_pos_catalog_exposes_only_fields_required_to_render_sellable_products(): void
    {
        $this->authenticateOwner();
        $product = $this->createCatalogProduct(true, 'AVAILABLE');
        $product->update([
            'description' => 'Internal product description not needed by the cashier catalog.',
            'image_path' => 'private/products/internal-image.png',
        ]);

        $this->getJson('/api/products?sales_channel=OFFLINE')
            ->assertOk()
            ->assertJsonPath('data.products.0.id', $product->id)
            ->assertJsonPath('data.products.0.name', $product->name)
            ->assertJsonPath('data.products.0.category.name', 'Checkout Category')
            ->assertJsonPath('data.products.0.prices.0.price', 12000)
            ->assertJsonMissingPath('data.products.0.description')
            ->assertJsonMissingPath('data.products.0.image_path')
            ->assertJsonMissingPath('data.products.0.is_active')
            ->assertJsonMissingPath('data.products.0.created_at')
            ->assertJsonMissingPath('data.products.0.updated_at');
    }

}
