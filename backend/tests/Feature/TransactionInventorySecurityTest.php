<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\TransactionStockUsage;
use App\Models\User;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransactionInventorySecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleSlug, string $email): User
    {
        $role = Role::create([
            'name' => ucfirst($roleSlug),
            'slug' => $roleSlug,
        ]);

        return User::create([
            'name' => ucfirst($roleSlug) . ' Inventory User',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
    }

    private function createPaidReadyTransaction(User $user): Transaction
    {
        $transaction = Transaction::create([
            'invoice_number' => 'LS-INVENTORY-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Inventaris',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'READY',
            'payment_status' => 'PAID',
            'subtotal' => 10000,
            'discount' => 0,
            'total' => 10000,
        ]);

        $transaction->payment()->create([
            'verified_by' => $user->id,
            'method' => 'CASH',
            'amount' => 10000,
            'paid_at' => now(),
        ]);

        return $transaction;
    }

    private function createCatalogItem(
        Transaction $transaction,
        string $temperature = 'ICED'
    ): TransactionItem {
        $category = Category::create([
            'name' => 'Minuman ' . uniqid(),
            'slug' => 'minuman-' . uniqid(),
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Es Teh Snapshot',
            'slug' => 'es-teh-' . uniqid(),
            'sku' => 'SKU-' . strtoupper(uniqid()),
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'AVAILABLE',
            'temperature_options' => ['HOT', 'ICED'],
        ]);

        return TransactionItem::create([
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'item_type' => 'CATALOG',
            'temperature' => $temperature,
            'product_name_snapshot' => 'Es Teh Snapshot',
            'unit_price' => 10000,
            'quantity' => 1,
            'subtotal' => 10000,
        ]);
    }

    private function createIngredient(
        string $name,
        string $stock = '10.000',
        string $unit = 'gram'
    ): Ingredient {
        return Ingredient::create([
            'name' => $name . '-' . uniqid(),
            'unit' => $unit,
            'current_stock' => $stock,
            'minimum_stock' => '1.000',
            'is_active' => true,
        ]);
    }

    public function test_owner_completes_paid_ready_order_and_records_exact_usage_snapshots(): void
    {
        $owner = $this->createUser('owner', 'owner-consumption@example.com');
        $transaction = $this->createPaidReadyTransaction($owner);
        $item = $this->createCatalogItem($transaction, 'ICED');
        $sugar = $this->createIngredient('Gula', '10.000', 'gram');
        $tea = $this->createIngredient('Teh', '5.000', 'gram');

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [
                    [
                        'transaction_item_id' => $item->id,
                        'ingredient_id' => $sugar->id,
                        'quantity' => '1.250',
                    ],
                    [
                        'transaction_item_id' => $item->id,
                        'ingredient_id' => $tea->id,
                        'quantity' => '0.500',
                    ],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.order_status', 'COMPLETED')
            ->assertJsonPath('data.payment_status', 'PAID')
            ->assertJsonPath('data.usage_count', 2);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $sugar->id,
            'current_stock' => '8.750',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $tea->id,
            'current_stock' => '4.500',
        ]);
        $this->assertDatabaseHas('transaction_ingredient_usages', [
            'transaction_item_id' => $item->id,
            'transaction_item_name_snapshot' => 'Es Teh Snapshot',
            'temperature_snapshot' => 'ICED',
            'ingredient_id' => $sugar->id,
            'quantity' => '1.250',
            'unit_snapshot' => 'gram',
        ]);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'TRANSACTION_INVENTORY_CONSUMED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_owner_can_confirm_zero_usage_without_creating_stock_movements(): void
    {
        $owner = $this->createUser('owner', 'owner-zero-usage@example.com');
        $transaction = $this->createPaidReadyTransaction($owner);
        $this->createCatalogItem($transaction);
        $ingredient = $this->createIngredient('No Recipe', '7.250');

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.order_status', 'COMPLETED')
            ->assertJsonPath('data.usage_count', 0);

        $this->assertDatabaseCount('transaction_inventory_consumptions', 1);
        $this->assertDatabaseCount('transaction_ingredient_usages', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '7.250',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.already_completed', true)
            ->assertJsonPath('data.usage_count', 0);

        $this->assertDatabaseCount('transaction_inventory_consumptions', 1);
    }

    public function test_staff_cannot_complete_order_or_write_inventory_usage(): void
    {
        $staff = $this->createUser('staff', 'staff-consumption@example.com');
        $transaction = $this->createPaidReadyTransaction($staff);
        $item = $this->createCatalogItem($transaction);
        $ingredient = $this->createIngredient('Staff Secret');

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [[
                    'transaction_item_id' => $item->id,
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '1.000',
                ]],
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
        ]);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_controller_rechecks_owner_role_when_role_middleware_is_bypassed(): void
    {
        $staff = $this->createUser('staff', 'staff-completion-bypass@example.com');
        $transaction = $this->createPaidReadyTransaction($staff);

        $this->withoutMiddleware(EnsureUserHasRole::class)
            ->actingAs($staff, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [],
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
        ]);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
    }

    public function test_completion_requires_ready_paid_order_and_matching_payment(): void
    {
        $owner = $this->createUser('owner', 'owner-unpaid-completion@example.com');
        $transaction = Transaction::create([
            'invoice_number' => 'LS-INVENTORY-UNPAID-' . uniqid(),
            'user_id' => $owner->id,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'READY',
            'payment_status' => 'UNPAID',
            'subtotal' => 10000,
            'discount' => 0,
            'total' => 10000,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
            'payment_status' => 'UNPAID',
        ]);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
    }

    public function test_insufficient_stock_rolls_back_completion_and_all_inventory_writes(): void
    {
        $owner = $this->createUser('owner', 'owner-stock-shortage@example.com');
        $transaction = $this->createPaidReadyTransaction($owner);
        $item = $this->createCatalogItem($transaction);
        $ingredient = $this->createIngredient('Shortage', '0.500');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [[
                    'transaction_item_id' => $item->id,
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '0.750',
                ]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '0.500',
        ]);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
        $this->assertDatabaseCount('transaction_ingredient_usages', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'TRANSACTION_INVENTORY_CONSUMED',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_usage_cannot_reference_an_item_from_another_transaction(): void
    {
        $owner = $this->createUser('owner', 'owner-cross-transaction-item@example.com');
        $targetTransaction = $this->createPaidReadyTransaction($owner);
        $otherTransaction = $this->createPaidReadyTransaction($owner);
        $foreignItem = $this->createCatalogItem($otherTransaction);
        $ingredient = $this->createIngredient('Cross Transaction');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$targetTransaction->id}/complete", [
                'usages' => [[
                    'transaction_item_id' => $foreignItem->id,
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '1.000',
                ]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('transactions', [
            'id' => $targetTransaction->id,
            'order_status' => 'READY',
        ]);
        $this->assertDatabaseHas('transactions', [
            'id' => $otherTransaction->id,
            'order_status' => 'READY',
        ]);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_manual_items_cannot_be_used_for_catalog_inventory_consumption(): void
    {
        $owner = $this->createUser('owner', 'owner-manual-item@example.com');
        $transaction = $this->createPaidReadyTransaction($owner);
        $manualItem = TransactionItem::create([
            'transaction_id' => $transaction->id,
            'product_id' => null,
            'item_type' => 'MANUAL',
            'product_name_snapshot' => 'Cireng',
            'unit_price' => 5000,
            'quantity' => 1,
            'subtotal' => 5000,
        ]);
        $ingredient = $this->createIngredient('Manual Item');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [[
                    'transaction_item_id' => $manualItem->id,
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '1.000',
                ]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
        ]);
    }

    public function test_generic_status_endpoint_cannot_bypass_inventory_completion(): void
    {
        $owner = $this->createUser('owner', 'owner-status-bypass@example.com');
        $transaction = $this->createPaidReadyTransaction($owner);

        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/transactions/{$transaction->id}/status", [
                'order_status' => 'COMPLETED',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
        ]);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
    }

    public function test_completion_cannot_bypass_stale_sale_time_recipe_unit_snapshot(): void
    {
        $owner = $this->createUser('owner', 'owner-stale-snapshot@example.com');
        $transaction = $this->createPaidReadyTransaction($owner);
        $item = $this->createCatalogItem($transaction, 'ICED');
        $ingredient = $this->createIngredient('Stale Unit Ingredient', '10.000', 'gram');

        DB::table('transaction_items')
            ->where('id', $item->id)
            ->update([
                'recipe_snapshot' => json_encode([[
                    'ingredient_id' => $ingredient->id,
                    'ingredient_name_snapshot' => $ingredient->name,
                    'temperature_key' => 'ICED',
                    'quantity_per_unit' => '1.000',
                    'unit_snapshot' => 'gram',
                ]], JSON_THROW_ON_ERROR),
            ]);
        $ingredient->update(['unit' => 'kg']);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recipes');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'READY',
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'unit' => 'kg',
            'current_stock' => '10.000',
        ]);
    }


    public function test_new_completion_rejects_transactions_with_legacy_stock_usage(): void
    {
        $owner = $this->createUser('owner', 'owner-legacy-usage-guard@example.com');
        $transaction = $this->createPaidReadyTransaction($owner);
        $transaction->update(['order_status' => 'COMPLETED']);
        $this->createCatalogItem($transaction);

        TransactionStockUsage::create([
            'transaction_id' => $transaction->id,
            'recorded_by' => $owner->id,
            'recorded_at' => now(),
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [],
            ])
            ->assertStatus(409);

        $this->assertDatabaseCount('transaction_inventory_consumptions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'COMPLETED',
            'payment_status' => 'PAID',
        ]);
    }


    public function test_completion_snapshots_known_weighted_average_cost_per_usage_line(): void
    {
        $owner = $this->createUser('owner', 'owner-cost-snapshot@example.com');
        $transaction = $this->createPaidReadyTransaction($owner);
        $item = $this->createCatalogItem($transaction);
        $ingredient = $this->createIngredient('Cost Snapshot Ingredient', '10.000', 'gram');
        $ingredient->update(['average_unit_cost' => '100.00']);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/complete", [
                'usages' => [[
                    'transaction_item_id' => $item->id,
                    'ingredient_id' => $ingredient->id,
                    'quantity' => '1.250',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.usage_count', 1);

        $this->assertDatabaseHas('transaction_ingredient_usages', [
            'transaction_item_id' => $item->id,
            'ingredient_id' => $ingredient->id,
            'quantity' => '1.250',
            'unit_snapshot' => 'gram',
            'unit_cost_snapshot_cents' => 10000,
            'line_cost_snapshot_cents' => 12500,
        ]);

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '8.750',
            'average_unit_cost' => '100.00',
        ]);
    }

}
