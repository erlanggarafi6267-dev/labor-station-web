<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionInputSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $this->owner = User::factory()->create([
            'role_id' => $role->id,
        ]);
    }

    public function test_checkout_rejects_item_total_that_would_overflow_signed_bigint(): void
    {
        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('Idempotency-Key', '123e4567-e89b-42d3-a456-426614174003')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [[
                    'item_type' => 'MANUAL',
                    'name' => 'High value item',
                    'unit_price' => PHP_INT_MAX,
                    'quantity' => 2,
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.unit_price');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
    }

    public function test_checkout_rejects_more_than_one_hundred_items(): void
    {
        $items = array_fill(0, 101, [
            'item_type' => 'MANUAL',
            'name' => 'Manual item',
            'unit_price' => 1000,
            'quantity' => 1,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => $items,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_transaction_search_is_case_insensitive_and_database_portable(): void
    {
        $transaction = Transaction::create([
            'invoice_number' => 'LS-SEARCH-CASE-01',
            'user_id' => $this->owner->id,
            'customer_name' => 'Pelanggan Uji',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 15000,
            'discount' => 0,
            'total' => 15000,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/transactions?search=ls-search-case-01')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $transaction->id);
    }

    public function test_transaction_listing_rejects_invalid_status_filters(): void
    {
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/transactions?order_status=ROOT&payment_status=REFUNDED')
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'order_status',
                'payment_status',
            ]);
    }

    public function test_transaction_listing_bounds_search_and_page_size(): void
    {
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/transactions?search=' . str_repeat('x', 101) . '&per_page=1000')
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'search',
                'per_page',
            ]);
    }


    public function test_checkout_replays_the_original_transaction_for_the_same_user_and_key(): void
    {
        $key = '123e4567-e89b-42d3-a456-426614174000';
        $payload = [
            'customer_name' => 'Pelanggan Idempotency',
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Kopi Uji',
                'unit_price' => 18000,
                'quantity' => 2,
            ]],
        ];

        $first = $this->actingAs($this->owner, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/transactions', $payload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'false');

        $transactionId = $first->json('data.id');

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/transactions', $payload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $transactionId);

        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('transaction_items', 1);
        $this->assertDatabaseCount('checkout_idempotency_keys', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->owner->id,
            'action' => 'CREATE_TRANSACTION',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transactionId,
        ]);
        $this->assertDatabaseHas('checkout_idempotency_keys', [
            'user_id' => $this->owner->id,
            'idempotency_key' => $key,
            'transaction_id' => $transactionId,
        ]);
    }

    public function test_checkout_rejects_reusing_a_key_with_a_different_payload(): void
    {
        $key = '123e4567-e89b-42d3-a456-426614174001';
        $payload = [
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Kopi Uji',
                'unit_price' => 18000,
                'quantity' => 1,
            ]],
        ];

        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/transactions', $payload)
            ->assertCreated();

        $changedPayload = $payload;
        $changedPayload['items'][0]['quantity'] = 2;

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/transactions', $changedPayload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_PAYLOAD_MISMATCH');

        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('transaction_items', 1);
        $this->assertDatabaseCount('checkout_idempotency_keys', 1);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_checkout_idempotency_key_is_scoped_to_the_authenticated_user(): void
    {
        $key = '123e4567-e89b-42d3-a456-426614174002';
        $payload = [
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Kopi Uji',
                'unit_price' => 18000,
                'quantity' => 1,
            ]],
        ];

        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/transactions', $payload)
            ->assertCreated();

        $otherUser = User::factory()->create([
            'role_id' => $this->owner->role_id,
        ]);

        $this->actingAs($otherUser, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/transactions', $payload)
            ->assertCreated();

        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseCount('checkout_idempotency_keys', 2);
    }

    public function test_checkout_requires_a_valid_idempotency_key(): void
    {
        $payload = [
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Kopi Uji',
                'unit_price' => 18000,
                'quantity' => 1,
            ]],
        ];

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('checkout_idempotency_keys', 0);
    }


    public function test_checkout_idempotency_hash_ignores_associative_json_key_order(): void
    {
        $key = '123e4567-e89b-42d3-a456-426614174005';
        $payload = [
            'sales_channel' => 'OFFLINE',
            'customer_name' => 'Pelanggan Canonical',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Kopi Canonical',
                'unit_price' => 12000,
                'quantity' => 1,
            ]],
        ];

        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/transactions', $payload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'false');

        $reorderedPayload = [
            'items' => [[
                'quantity' => 1,
                'unit_price' => 12000,
                'name' => 'Kopi Canonical',
                'item_type' => 'MANUAL',
            ]],
            'customer_name' => 'Pelanggan Canonical',
            'sales_channel' => 'OFFLINE',
        ];

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/transactions', $reorderedPayload)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'true');

        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('transaction_items', 1);
        $this->assertDatabaseCount('checkout_idempotency_keys', 1);
    }



    public function test_checkout_rejects_catalog_product_unavailable_for_selected_channel(): void
    {
        $category = Category::create([
            'name' => 'Coffee Channel Test',
            'slug' => 'coffee-channel-test',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Unavailable Coffee',
            'slug' => 'unavailable-coffee',
            'is_active' => true,
            'offline_status' => 'UNAVAILABLE',
            'grabfood_status' => 'AVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 18000,
            'is_active' => true,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('Idempotency-Key', '123e4567-e89b-42d3-a456-426614174020')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [[
                    'item_type' => 'CATALOG',
                    'product_id' => $product->id,
                    'quantity' => 1,
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.product_id');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseCount('checkout_idempotency_keys', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_checkout_rejects_catalog_product_in_inactive_category(): void
    {
        $category = Category::create([
            'name' => 'Inactive Coffee',
            'slug' => 'inactive-coffee',
            'is_active' => false,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Archived Coffee',
            'slug' => 'archived-coffee',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 18000,
            'is_active' => true,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('Idempotency-Key', '123e4567-e89b-42d3-a456-426614174021')
            ->postJson('/api/transactions', [
                'sales_channel' => 'OFFLINE',
                'items' => [[
                    'item_type' => 'CATALOG',
                    'product_id' => $product->id,
                    'quantity' => 1,
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.product_id');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseCount('checkout_idempotency_keys', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }


    public function test_transaction_responses_expose_only_allowlisted_fields(): void
    {
        $transaction = Transaction::create([
            'invoice_number' => 'LS-ALLOWLIST-01',
            'user_id' => $this->owner->id,
            'customer_name' => 'Pelanggan Uji',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 15000,
            'discount' => 0,
            'total' => 15000,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/transactions')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'data' => [[
                        'id',
                        'invoice_number',
                        'sales_channel',
                        'order_status',
                        'payment_status',
                        'items',
                        'payment',
                        'user' => ['id', 'name'],
                    ]],
                ],
            ])
            ->assertJsonMissingPath('data.data.0.user_id')
            ->assertJsonMissingPath('data.data.0.user.email')
            ->assertJsonMissingPath('data.data.0.user.password');

        $this->getJson('/api/transactions/' . $transaction->id)
            ->assertOk()
            ->assertJsonPath('data.id', $transaction->id)
            ->assertJsonMissingPath('data.user_id')
            ->assertJsonMissingPath('data.user.email')
            ->assertJsonMissingPath('data.user.password');
    }

}
