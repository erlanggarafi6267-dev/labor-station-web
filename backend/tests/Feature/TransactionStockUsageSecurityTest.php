<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\TransactionInventoryConsumption;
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


    public function test_stock_usage_rejects_payment_method_incompatible_with_offline_channel(): void
    {
        $owner = $this->createUser('usage-wrong-payment-method@example.com');
        $transaction = $this->createPaidCompletedTransaction($owner);
        $ingredient = $this->createIngredient('Method Check Ingredient');

        $transaction->payment()->update(['method' => 'GRAB_PLATFORM']);

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'quantity' => '2.500',
                    ],
                ],
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '100.000',
        ]);
        $this->assertDatabaseCount('transaction_stock_usages', 0);
        $this->assertDatabaseCount('stock_movements', 0);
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

    public function test_stock_usage_show_rechecks_owner_role_without_role_middleware(): void
    {
        $staff = $this->createUser(
            'usage-controller-staff@example.com',
            'staff'
        );

        $transaction = $this->createPaidCompletedTransaction($staff);

        $response = $this
            ->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}/stock-usage");

        $response->assertForbidden();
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

        $originalMovementId = DB::table('stock_movements')
            ->where('transaction_id', $transaction->id)
            ->where('type', 'OUT')
            ->value('id');

        $usageMovementId = DB::table('transaction_stock_usage_items')
            ->where('ingredient_id', $ingredient->id)
            ->value('stock_movement_id');

        $this->assertSame((int) $originalMovementId, (int) $usageMovementId);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Refund untuk pengujian pemulihan stok.',
            ])
            ->assertCreated();

        $refundId = $transaction->refund()->value('id');
        $restoration = DB::table('stock_movements')
            ->where('refund_id', $refundId)
            ->where('type', 'IN')
            ->first();

        $this->assertNotNull($restoration);
        $this->assertSame((int) $originalMovementId, (int) $restoration->reverses_movement_id);

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '100.000',
        ]);

        $this->assertDatabaseHas('stock_movements', [
            'id' => $restoration->id,
            'ingredient_id' => $ingredient->id,
            'transaction_id' => $transaction->id,
            'type' => 'IN',
            'quantity' => '2.500',
            'refund_id' => $refundId,
            'reverses_movement_id' => $originalMovementId,
        ]);

        $this->assertDatabaseCount('stock_movements', 2);

        // Replaying a refund request must not restore stock or append another
        // reversal movement for the same financial transaction.
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Percobaan refund duplikat.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('transaction');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '100.000',
        ]);
        $this->assertDatabaseCount('refunds', 1);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_refund_rejects_mismatched_stock_ledger_without_mutating_state(): void
    {
        $owner = $this->createUser('usage-refund-ledger-owner@example.com');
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

        $movementId = DB::table('stock_movements')
            ->where('transaction_id', $transaction->id)
            ->where('type', 'OUT')
            ->value('id');

        DB::table('stock_movements')
            ->where('id', $movementId)
            ->update(['quantity' => '9.000']);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Ledger stok tidak konsisten.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '97.500',
        ]);

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'TRANSACTION_REFUNDED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
        ]);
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

    public function test_transaction_detail_rechecks_current_role_before_disclosing_stock_usage(): void
    {
        $owner = $this->createUser('usage-role-downgrade-owner@example.com');
        $owner->load('role');

        $transaction = $this->createPaidCompletedTransaction($owner);
        $ingredient = $this->createIngredient('Role Sensitive Ingredient');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [
                    [
                        'ingredient_id' => $ingredient->id,
                        'quantity' => '1.000',
                    ],
                ],
            ])
            ->assertCreated();

        $staffRole = Role::firstOrCreate(
            ['slug' => 'staff'],
            ['name' => 'Staff']
        );

        DB::table('users')
            ->where('id', $owner->id)
            ->update(['role_id' => $staffRole->id]);

        // The demoted Staff account retains ordinary transaction-read access,
        // but must no longer receive Owner-only stock-usage relations.
        $viewPermission = Permission::firstOrCreate(
            ['slug' => 'transaction.view'],
            ['name' => 'View Transactions']
        );
        $owner->permissions()->attach($viewPermission->id);

        // Reuse the previously authenticated model with its stale Owner relation.
        $response = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}");

        $response->assertOk()
            ->assertJsonMissingPath('data.stock_usage');
    }


    public function test_legacy_refund_invalidates_cost_basis_without_historical_snapshot(): void
    {
        $owner = $this->createUser('usage-legacy-cost-refund-owner@example.com');
        $transaction = $this->createPaidCompletedTransaction($owner);
        $ingredient = $this->createIngredient('Legacy Cost Refund Ingredient');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '2.500',
                ]],
            ])
            ->assertCreated();

        // Simulate a cost basis entered after the legacy sale. The legacy
        // ledger has no historical unit-cost snapshot to value returned stock.
        DB::table('ingredients')
            ->where('id', $ingredient->id)
            ->update(['average_unit_cost' => '123.45']);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Uji invalidasi cost basis legacy.',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '100.000',
            'average_unit_cost' => null,
        ]);

        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'transaction_id' => $transaction->id,
            'type' => 'IN',
            'quantity' => '2.500',
        ]);
    }

    public function test_legacy_stock_usage_cannot_be_written_after_new_inventory_consumption(): void
    {
        $owner = $this->createUser('usage-new-ledger-owner@example.com');
        $transaction = $this->createPaidCompletedTransaction($owner);
        $ingredient = $this->createIngredient('New Ledger Ingredient');

        TransactionInventoryConsumption::create([
            'transaction_id' => $transaction->id,
            'recorded_by' => $owner->id,
            'recorded_at' => now(),
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/stock-usage", [
                'items' => [[
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '2.500',
                ]],
            ])
            ->assertStatus(409);

        $this->assertDatabaseCount('transaction_stock_usages', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '100.000',
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
    }


    public function test_transaction_reads_recheck_view_permission_when_permission_middleware_is_bypassed(): void
    {
        $staff = $this->createUser(
            'transaction-read-bypass@example.com',
            'staff'
        );
        $transaction = $this->createPaidCompletedTransaction($staff);

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson('/api/transactions')
            ->assertForbidden();

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($staff, 'sanctum')
            ->getJson("/api/transactions/{$transaction->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'user_id' => $staff->id,
        ]);
    }


}