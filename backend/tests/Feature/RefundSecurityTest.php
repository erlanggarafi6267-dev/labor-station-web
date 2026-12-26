<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserHasPermission;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionIngredientUsage;
use App\Models\TransactionInventoryConsumption;
use App\Models\TransactionItem;
use App\Models\User;
use App\Support\StockCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefundSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createCashier(string $email, bool $canRefund = true): User
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $user = User::create([
            'name' => 'Refund Cashier',
            'email' => $email,
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        if ($canRefund) {
            $permission = Permission::firstOrCreate(
                ['slug' => 'transaction.refund'],
                ['name' => 'Memproses Refund Transaksi']
            );
            $user->permissions()->attach($permission->id);
        }

        return $user;
    }

    private function createPaidTransaction(
        User $user,
        string $channel = 'OFFLINE',
        string $orderStatus = 'COMPLETED',
        int $total = 15000,
        string $method = 'QRIS'
    ): Transaction {
        $transaction = Transaction::create([
            'invoice_number' => 'LS-REFUND-' . uniqid(),
            'user_id' => $user->id,
            'customer_name' => 'Pelanggan Refund',
            'sales_channel' => $channel,
            'order_status' => $orderStatus,
            'payment_status' => 'PAID',
            'subtotal' => $total,
            'discount' => 0,
            'total' => $total,
            'payout_status' => $channel === 'GRABFOOD' ? 'PENDING' : null,
        ]);

        $transaction->payment()->create([
            'verified_by' => $user->id,
            'method' => $channel === 'GRABFOOD' ? 'GRAB_PLATFORM' : $method,
            'amount' => $total,
            'paid_at' => now(),
        ]);

        return $transaction;
    }

    private function createInventoryConsumption(
        Transaction $transaction,
        User $recordedBy,
        Ingredient $ingredient,
        string $quantity = '1.250'
    ): array {
        $transactionItem = TransactionItem::create([
            'transaction_id' => $transaction->id,
            'product_id' => null,
            'item_type' => 'MANUAL',
            'temperature' => null,
            'product_name_snapshot' => 'Item Refund Inventory',
            'unit_price' => 15000,
            'quantity' => 1,
            'subtotal' => 15000,
            'recipe_snapshot' => [],
        ]);

        $quantityMilli = (int) round((float) $quantity * 1000);
        $unitCostSnapshotCents = StockCost::parseMoneyCents($ingredient->average_unit_cost);
        $lineCostSnapshotCents = $unitCostSnapshotCents === null
            ? null
            : StockCost::calculateLineCostCents($quantityMilli, $unitCostSnapshotCents);
        $stockBefore = (int) round((float) $ingredient->current_stock * 1000);
        $stockAfter = $stockBefore - $quantityMilli;

        $consumption = TransactionInventoryConsumption::create([
            'transaction_id' => $transaction->id,
            'recorded_by' => $recordedBy->id,
            'recorded_at' => now(),
        ]);

        $movement = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'transaction_id' => $transaction->id,
            'user_id' => $recordedBy->id,
            'type' => 'OUT',
            'quantity' => $quantity,
            'stock_before' => number_format($stockBefore / 1000, 3, '.', ''),
            'stock_after' => number_format($stockAfter / 1000, 3, '.', ''),
            'reason' => 'Pemakaian transaksi ' . $transaction->invoice_number,
            'movement_at' => now(),
        ]);

        $usage = TransactionIngredientUsage::create([
            'consumption_id' => $consumption->id,
            'transaction_item_id' => $transactionItem->id,
            'transaction_item_name_snapshot' => $transactionItem->product_name_snapshot,
            'temperature_snapshot' => null,
            'ingredient_id' => $ingredient->id,
            'stock_movement_id' => $movement->id,
            'quantity' => $quantity,
            'unit_snapshot' => $ingredient->unit,
            'unit_cost_snapshot_cents' => $unitCostSnapshotCents,
            'line_cost_snapshot_cents' => $lineCostSnapshotCents,
        ]);

        $ingredient->update([
            'current_stock' => number_format($stockAfter / 1000, 3, '.', ''),
        ]);

        return [$consumption, $usage, $movement, $transactionItem];
    }

    public function test_controller_denies_refund_before_validation_without_permission(): void
    {
        $user = $this->createCashier(
            'refund-validation-probe@example.com',
            false
        );
        $transaction = $this->createPaidTransaction($user);

        $this->withoutMiddleware(EnsureUserHasPermission::class)
            ->actingAs($user, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => '',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('refunds', [
            'transaction_id' => $transaction->id,
        ]);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
    }

    public function test_cashier_can_refund_paid_offline_transaction_and_original_payment_is_preserved(): void
    {
        $cashier = $this->createCashier('refund-success@example.com');
        $transaction = $this->createPaidTransaction($cashier, orderStatus: 'NEW', method: 'QRIS');

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Pelanggan membatalkan pesanan.',
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.amount', 15000)
            ->assertJsonPath('data.method', 'CASH');

        $this->assertDatabaseHas('refunds', [
            'transaction_id' => $transaction->id,
            'processed_by' => $cashier->id,
            'amount' => 15000,
            'method' => 'CASH',
            'reason' => 'Pelanggan membatalkan pesanan.',
        ]);

        $this->assertDatabaseHas('payments', [
            'transaction_id' => $transaction->id,
            'method' => 'QRIS',
            'amount' => 15000,
        ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'REFUNDED',
            'order_status' => 'NEW',
        ]);

        $this->assertDatabaseCount('stock_movements', 0);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $cashier->id,
            'action' => 'TRANSACTION_REFUNDED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_refund_is_rejected_for_grabfood_transaction(): void
    {
        $cashier = $this->createCashier('refund-grab@example.com');
        $transaction = $this->createPaidTransaction($cashier, channel: 'GRABFOOD');

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Refund test GrabFood.',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
    }


    public function test_refund_rejects_payment_method_that_does_not_match_offline_channel(): void
    {
        $cashier = $this->createCashier('refund-wrong-payment-method@example.com');
        $transaction = $this->createPaidTransaction($cashier);

        $transaction->payment()->update(['method' => 'GRAB_PLATFORM']);

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Validasi metode pembayaran offline.',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'TRANSACTION_REFUNDED',
            'entity_id' => $transaction->id,
        ]);
    }


    public function test_unpaid_transaction_cannot_be_refunded(): void
    {
        $cashier = $this->createCashier('refund-unpaid@example.com');
        $transaction = Transaction::create([
            'invoice_number' => 'LS-REFUND-UNPAID-' . uniqid(),
            'user_id' => $cashier->id,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 10000,
            'discount' => 0,
            'total' => 10000,
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Belum dibayar.',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_transaction_can_only_be_refunded_once(): void
    {
        $cashier = $this->createCashier('refund-duplicate@example.com');
        $transaction = $this->createPaidTransaction($cashier);

        $url = "/api/transactions/{$transaction->id}/refund";
        $payload = ['reason' => 'Refund duplikat test.'];

        $this->actingAs($cashier, 'sanctum')->postJson($url, $payload)->assertCreated();
        $this->actingAs($cashier, 'sanctum')->postJson($url, $payload)->assertUnprocessable();

        $this->assertDatabaseCount('refunds', 1);
    }

    public function test_cashier_without_refund_permission_is_forbidden(): void
    {
        $cashier = $this->createCashier('refund-forbidden@example.com', false);
        $transaction = $this->createPaidTransaction($cashier);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Tidak punya permission.',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_revoked_refund_permission_blocks_subsequent_refund(): void
    {
        $ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $owner = User::create([
            'name' => 'Test Owner',
            'email' => 'refund-revoke-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);

        $cashier = $this->createCashier('refund-revoked-cashier@example.com');
        $transaction = $this->createPaidTransaction($cashier);
        $permission = Permission::where('slug', 'transaction.refund')->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/owner/users/{$cashier->id}/permissions", [
                'permissions' => [],
            ])
            ->assertOk();

        $this->assertDatabaseMissing('user_permissions', [
            'user_id' => $cashier->id,
            'permission_id' => $permission->id,
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Percobaan setelah permission dicabut.',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
    }

    public function test_guest_cannot_refund_transaction(): void
    {
        $cashier = $this->createCashier('refund-guest@example.com');
        $transaction = $this->createPaidTransaction($cashier);

        $this->postJson("/api/transactions/{$transaction->id}/refund", [
            'reason' => 'Guest request.',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_refund_requires_a_reason(): void
    {
        $cashier = $this->createCashier('refund-reason@example.com');
        $transaction = $this->createPaidTransaction($cashier);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => ' ',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_refund_restores_new_inventory_consumption_with_reversal_links(): void
    {
        $cashier = $this->createCashier('refund-new-inventory@example.com');
        $ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $owner = User::create([
            'name' => 'Inventory Owner',
            'email' => 'refund-new-inventory-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);
        $transaction = $this->createPaidTransaction($cashier);
        $ingredient = Ingredient::create([
            'name' => 'Gula Refund Inventory',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '1.000',
            'average_unit_cost' => '100.00',
            'is_active' => true,
        ]);

        [$consumption, $usage, $originalMovement] = $this->createInventoryConsumption(
            $transaction,
            $owner,
            $ingredient
        );

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Refund dengan pemulihan stok.',
            ])
            ->assertCreated();

        $refundId = \DB::table('refunds')
            ->where('transaction_id', $transaction->id)
            ->value('id');

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
            'average_unit_cost' => '100.00',
        ]);
        $this->assertDatabaseHas('transaction_inventory_restorations', [
            'transaction_id' => $transaction->id,
            'refund_id' => $refundId,
            'restored_by' => $cashier->id,
        ]);
        $this->assertDatabaseHas('transaction_ingredient_restorations', [
            'usage_id' => $usage->id,
            'quantity' => '1.250',
            'unit_snapshot' => 'gram',
            'unit_cost_snapshot_cents' => 10000,
            'line_cost_snapshot_cents' => 12500,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'transaction_id' => $transaction->id,
            'refund_id' => $refundId,
            'reverses_movement_id' => $originalMovement->id,
            'type' => 'IN',
            'quantity' => '1.250',
            'stock_before' => '8.750',
            'stock_after' => '10.000',
        ]);
        $this->assertDatabaseHas('transaction_inventory_consumptions', [
            'id' => $consumption->id,
            'transaction_id' => $transaction->id,
        ]);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_refund_rejects_malformed_current_cost_basis_without_restoring_stock(): void
    {
        if (\Illuminate\Support\Facades\DB::getDriverName() === 'pgsql') {
            $this->markTestSkipped('Malformed DECIMAL values cannot be stored by PostgreSQL.');
        }

        $cashier = $this->createCashier('refund-corrupt-cost@example.com');
        $ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $owner = User::create([
            'name' => 'Inventory Owner',
            'email' => 'refund-corrupt-cost-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);
        $transaction = $this->createPaidTransaction($cashier);
        $ingredient = Ingredient::create([
            'name' => 'Bahan Cost Corrupt Refund',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '1.000',
            'average_unit_cost' => '100.00',
            'is_active' => true,
        ]);
        $this->createInventoryConsumption($transaction, $owner, $ingredient, '1.250');

        \Illuminate\Support\Facades\DB::table('ingredients')
            ->where('id', $ingredient->id)
            ->update(['average_unit_cost' => 'not-a-money-value']);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Cost basis tidak valid.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '8.750',
            'average_unit_cost' => 'not-a-money-value',
        ]);
        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_refund_restores_each_ingredient_with_its_own_immutable_cost_snapshot(): void
    {
        $cashier = $this->createCashier('refund-multi-cost@example.com');
        $ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $owner = User::create([
            'name' => 'Inventory Owner',
            'email' => 'refund-multi-cost-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);
        $transaction = $this->createPaidTransaction($cashier);

        $firstIngredient = Ingredient::create([
            'name' => 'Gula Multi Cost Refund',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '1.000',
            'average_unit_cost' => '100.00',
            'is_active' => true,
        ]);
        [$consumption, $firstUsage] = $this->createInventoryConsumption(
            $transaction,
            $owner,
            $firstIngredient,
            '1.250'
        );

        $secondIngredient = Ingredient::create([
            'name' => 'Susu Multi Cost Refund',
            'unit' => 'ml',
            'current_stock' => '20.000',
            'minimum_stock' => '1.000',
            'average_unit_cost' => '200.00',
            'is_active' => true,
        ]);
        $secondItem = TransactionItem::create([
            'transaction_id' => $transaction->id,
            'product_id' => null,
            'item_type' => 'MANUAL',
            'temperature' => null,
            'product_name_snapshot' => 'Item Susu Refund',
            'unit_price' => 15000,
            'quantity' => 1,
            'subtotal' => 15000,
            'recipe_snapshot' => [],
        ]);
        $secondMovement = StockMovement::create([
            'ingredient_id' => $secondIngredient->id,
            'transaction_id' => $transaction->id,
            'user_id' => $owner->id,
            'type' => 'OUT',
            'quantity' => '2.000',
            'stock_before' => '20.000',
            'stock_after' => '18.000',
            'reason' => 'Pemakaian transaksi ' . $transaction->invoice_number,
            'movement_at' => now(),
        ]);
        $secondUsage = TransactionIngredientUsage::create([
            'consumption_id' => $consumption->id,
            'transaction_item_id' => $secondItem->id,
            'transaction_item_name_snapshot' => $secondItem->product_name_snapshot,
            'temperature_snapshot' => null,
            'ingredient_id' => $secondIngredient->id,
            'stock_movement_id' => $secondMovement->id,
            'quantity' => '2.000',
            'unit_snapshot' => 'ml',
            'unit_cost_snapshot_cents' => 20000,
            'line_cost_snapshot_cents' => 40000,
        ]);
        $secondIngredient->update(['current_stock' => '18.000']);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Refund dengan beberapa bahan baku.',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('transaction_ingredient_restorations', [
            'usage_id' => $firstUsage->id,
            'unit_cost_snapshot_cents' => 10000,
            'line_cost_snapshot_cents' => 12500,
        ]);
        $this->assertDatabaseHas('transaction_ingredient_restorations', [
            'usage_id' => $secondUsage->id,
            'unit_cost_snapshot_cents' => 20000,
            'line_cost_snapshot_cents' => 40000,
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $firstIngredient->id,
            'current_stock' => '10.000',
            'average_unit_cost' => '100.00',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $secondIngredient->id,
            'current_stock' => '20.000',
            'average_unit_cost' => '200.00',
        ]);
    }

    public function test_refund_is_blocked_if_inventory_usage_unit_changed_since_consumption(): void
    {
        $cashier = $this->createCashier('refund-unit-change@example.com');
        $ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner']);
        $owner = User::create([
            'name' => 'Inventory Owner',
            'email' => 'refund-unit-change-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);
        $transaction = $this->createPaidTransaction($cashier);
        $ingredient = Ingredient::create([
            'name' => 'Tepung Refund Unit',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '1.000',
            'average_unit_cost' => '100.00',
            'is_active' => true,
        ]);

        $this->createInventoryConsumption($transaction, $owner, $ingredient);
        $ingredient->update(['unit' => 'kg']);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Unit sudah berubah.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock');

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseCount('transaction_inventory_restorations', 0);
        $this->assertDatabaseCount('transaction_ingredient_restorations', 0);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'unit' => 'kg',
            'current_stock' => '8.750',
        ]);
    }


    public function test_refund_of_unvalued_consumption_invalidates_a_later_cost_basis(): void
    {
        $cashier = $this->createCashier('refund-unvalued-cost@example.com');
        $transaction = $this->createPaidTransaction($cashier);
        $ingredient = Ingredient::create([
            'name' => 'Unvalued Refund Ingredient',
            'unit' => 'gram',
            'current_stock' => '10.000',
            'minimum_stock' => '1.000',
            'average_unit_cost' => null,
            'is_active' => true,
        ]);

        $this->createInventoryConsumption(
            $transaction,
            $cashier,
            $ingredient,
            '1.250'
        );

        // A later reconciliation must not retroactively assign a cost to the
        // historical stock usage that was consumed with an unknown cost basis.
        $ingredient->update(['average_unit_cost' => '200.00']);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Refund stok dengan HPP historis tidak diketahui.',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
            'average_unit_cost' => null,
        ]);
        $this->assertDatabaseHas('transaction_ingredient_restorations', [
            'usage_id' => TransactionIngredientUsage::query()
                ->where('ingredient_id', $ingredient->id)
                ->value('id'),
            'unit_cost_snapshot_cents' => null,
            'line_cost_snapshot_cents' => null,
        ]);
    }


    public function test_refund_response_exposes_only_public_refund_and_processor_fields(): void
    {
        $cashier = $this->createCashier('refund-response-allowlist@example.com');
        $transaction = $this->createPaidTransaction($cashier);

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Customer requested a full refund.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.method', 'CASH')
            ->assertJsonPath('data.processor.id', $cashier->id)
            ->assertJsonPath('data.processor.name', $cashier->name);

        $refund = $response->json('data');
        $this->assertEqualsCanonicalizing([
            'id', 'amount', 'method', 'reason', 'refunded_at', 'created_at', 'processor',
        ], array_keys($refund));
        $this->assertEqualsCanonicalizing(
            ['id', 'name'],
            array_keys($refund['processor'])
        );
        $this->assertArrayNotHasKey('transaction_id', $refund);
        $this->assertArrayNotHasKey('processed_by', $refund);
        $this->assertArrayNotHasKey('email', $refund['processor']);
    }

}