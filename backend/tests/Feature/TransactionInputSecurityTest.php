<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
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
}
