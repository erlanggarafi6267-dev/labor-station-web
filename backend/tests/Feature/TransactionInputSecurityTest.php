<?php

namespace Tests\Feature;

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

}
