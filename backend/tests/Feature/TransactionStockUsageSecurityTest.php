<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransactionStockUsageSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, string $roleSlug = 'owner'): User
    {
        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucfirst($roleSlug)]
        );

        return User::create([
            'name' => ucfirst($roleSlug) . ' Test',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function createPaidCompletedTransaction(User $user): Transaction
    {
        $transaction = Transaction::create([
            'invoice_number' => 'LS-USAGE-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Test',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'subtotal' => 20000,
            'discount' => 0,
            'total' => 20000,
            'completed_at' => now(),
        ]);

        $transaction->payment()->create([
            'verified_by' => $user->id,
            'method' => 'CASH',
            'amount' => 20000,
            'paid_at' => now(),
        ]);

        return $transaction;
    }

    private function createIngredient(string $name = 'Susu'): Ingredient
    {
        return Ingredient::create([
            'name' => $name,
            'unit' => 'ml',
            'current_stock' => '100.000',
            'minimum_stock' => '5.000',
            'is_active' => true,
        ]);
    }

    public function test_owner_can_record_actual_usage_for_paid_completed_invoice(): void
    {
        $owner = $this->createUser('usage-owner@example.com');
        $transaction = $this->createPaidCompletedTransaction($owner);
        $ingredient = $this->createIngredient();

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'quantity' => '2.500',
                    ],
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.items.0.quantity', '2.500');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '97.500',
        ]);

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'transaction_id' => $transaction->id,
            'type' => 'OUT',
            'quantity' => '2.500',
            'stock_before' => '100.000',
            'stock_after' => '97.500',
        ]);

        $this->assertDatabaseHas('transaction_stock_usages', [
            'transaction_id' => $transaction->id,
            'recorded_by' => $owner->id,
        ]);
    }

    public function test_non_owner_cannot_record_or_view_stock_usage(): void
    {
        $staff = $this->createUser('usage-staff@example.com', 'staff');
        $transaction = $this->createPaidCompletedTransaction($staff);
        $ingredient = $this->createIngredient();

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'quantity' => '1.000',
                    ],
                ],
            ])
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}/stock-usage")
            ->assertForbidden();

        $this->assertDatabaseCount('transaction_stock_usages', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '100.000',
        ]);
    }

    public function test_unpaid_or_incomplete_invoice_cannot_record_stock_usage(): void
    {
        $owner = $this->createUser('usage-state-owner@example.com');
        $transaction = $this->createPaidCompletedTransaction($owner);
        $transaction->update([
            'payment_status' => 'UNPAID',
        ]);
        $ingredient = $this->createIngredient();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'quantity' => '1.000',
                    ],
                ],
            ])
            ->assertUnprocessable();

        $transaction->update([
            'payment_status' => 'PAID',
            'order_status' => 'READY',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'quantity' => '1.000',
                    ],
                ],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('transaction_stock_usages', 0);
    }

    public function test_usage_is_immutable_and_cannot_reduce_stock_twice(): void
    {
        $owner = $this->createUser('usage-duplicate-owner@example.com');
        $transaction = $this->createPaidCompletedTransaction($owner);
        $ingredient = $this->createIngredient();

        $payload = [
            'items' => [
                [
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '2.000',
                ],
            ],
        ];

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", $payload)
            ->assertCreated();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", $payload)
            ->assertUnprocessable();

        $this->assertDatabaseCount('transaction_stock_usages', 1);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '98.000',
        ]);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_refund_restores_exact_recorded_usage_once(): void
    {
        $owner = $this->createUser('usage-refund-owner@example.com');
        $transaction = $this->createPaidCompletedTransaction($owner);
        $ingredient = $this->createIngredient();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'quantity' => '2.500',
                    ],
                ],
            ])
            ->assertCreated();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Refund untuk pengujian pemulihan stok.',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '100.000',
        ]);

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'transaction_id' => $transaction->id,
            'type' => 'IN',
            'quantity' => '2.500',
            'refund_id' => $transaction->refund()->value('id'),
        ]);

        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_refund_rolls_back_when_original_stock_movement_does_not_match_usage(): void
    {
        $owner = $this->createUser('usage-refund-corrupt@example.com');
        $transaction = $this->createPaidCompletedTransaction($owner);
        $ingredient = $this->createIngredient();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '2.500',
                ]],
            ])
            ->assertCreated();

        $movementId = $transaction->stockUsage()
            ->firstOrFail()
            ->items()
            ->value('stock_movement_id');

        DB::table('stock_movements')
            ->where('id', $movementId)
            ->update(['quantity' => '3.000']);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Data stok tidak konsisten.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock');

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '97.500',
        ]);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_refund_before_usage_prevents_later_stock_usage(): void
    {
        $owner = $this->createUser('usage-refund-first@example.com');
        $transaction = $this->createPaidCompletedTransaction($owner);
        $ingredient = $this->createIngredient();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Refund sebelum input pemakaian.',
            ])
            ->assertCreated();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'quantity' => '2.500',
                    ],
                ],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('transaction_stock_usages', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '100.000',
        ]);
    }
}