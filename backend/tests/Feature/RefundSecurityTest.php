<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionInventoryConsumption;
use App\Models\TransactionIngredientUsage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RefundSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createCashier(string $email, bool $canRefund = true, bool $openShift = true, int $openingCash = 100000): User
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

            $shiftPermission = Permission::firstOrCreate(
                ['slug' => 'cash_shift.manage'],
                ['name' => 'Manage Cash Shift']
            );
            $user->permissions()->attach($shiftPermission->id);

            if ($openShift) {
                CashShift::create([
                    'shift_number' => 'CSH-' . Str::upper((string) Str::ulid()),
                    'idempotency_key' => (string) Str::uuid(),
                    'request_hash' => hash('sha256', $email),
                    'cashier_id' => $user->id,
                    'opened_by' => $user->id,
                    'opening_cash' => $openingCash,
                    'status' => 'OPEN',
                    'opened_at' => now(),
                ]);
            }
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
            ->assertJsonPath('data.method', 'CASH')
            ->assertJsonMissingPath('data.transaction_id')
            ->assertJsonMissingPath('data.processed_by');

        $cashShift = CashShift::query()
            ->where('cashier_id', $cashier->id)
            ->firstOrFail();

        $this->assertDatabaseHas('refunds', [
            'transaction_id' => $transaction->id,
            'processed_by' => $cashier->id,
            'cash_shift_id' => $cashShift->id,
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

    public function test_refund_permission_without_cash_shift_permission_is_not_enough(): void
    {
        $role = Role::create(['name' => 'Staff', 'slug' => 'staff']);
        $cashier = User::create([
            'name' => 'Refund Only Cashier',
            'email' => 'refund-only-cashier@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);
        $permission = Permission::firstOrCreate(
            ['slug' => 'transaction.refund'],
            ['name' => 'Memproses Refund Transaksi']
        );
        $cashier->permissions()->attach($permission->id);
        $transaction = $this->createPaidTransaction($cashier);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Tidak memiliki izin kas laci.',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('refunds', 0);
    }

    public function test_cash_refund_requires_an_open_shift_and_sufficient_drawer_balance(): void
    {
        $noShiftCashier = $this->createCashier(
            'refund-no-shift@example.com',
            true,
            false
        );
        $noShiftTransaction = $this->createPaidTransaction($noShiftCashier);

        $this->actingAs($noShiftCashier, 'sanctum')
            ->postJson("/api/transactions/{$noShiftTransaction->id}/refund", [
                'reason' => 'Refund tanpa shift aktif.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cash_shift');

        $lowCashier = $this->createCashier(
            'refund-low-cash@example.com',
            true,
            true,
            100
        );
        $lowCashTransaction = $this->createPaidTransaction($lowCashier);

        $this->actingAs($lowCashier, 'sanctum')
            ->postJson("/api/transactions/{$lowCashTransaction->id}/refund", [
                'reason' => 'Saldo kas laci tidak cukup.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cash_shift');

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $lowCashTransaction->id,
            'payment_status' => 'PAID',
        ]);
    }

    public function test_refund_restores_exact_usage_snapshot_and_keeps_completed_order_status(): void
    {
        $cashier = $this->createCashier('refund-restore-stock@example.com');
        $transaction = $this->createPaidTransaction(
            $cashier,
            orderStatus: 'COMPLETED'
        );

        $category = Category::create([
            'name' => 'Kategori Refund',
            'slug' => 'kategori-refund',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Produk Refund',
            'slug' => 'produk-refund',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);
        $item = $transaction->items()->create([
            'product_id' => $product->id,
            'item_type' => 'CATALOG',
            'temperature' => 'ICED',
            'product_name_snapshot' => 'Produk Snapshot',
            'unit_price' => 15000,
            'quantity' => 1,
            'subtotal' => 15000,
        ]);

        $ingredient = Ingredient::create([
            'name' => 'Gula Refund',
            'unit' => 'gram',
            'current_stock' => '8.750',
            'minimum_stock' => '0.500',
            'is_active' => false,
        ]);

        $consumption = TransactionInventoryConsumption::create([
            'transaction_id' => $transaction->id,
            'recorded_by' => $cashier->id,
            'recorded_at' => now(),
        ]);

        $outMovement = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $cashier->id,
            'type' => 'OUT',
            'quantity' => '1.250',
            'stock_before' => '10.000',
            'stock_after' => '8.750',
            'reason' => 'Pemakaian transaksi test',
            'movement_at' => now(),
        ]);

        $usage = TransactionIngredientUsage::create([
            'consumption_id' => $consumption->id,
            'transaction_item_id' => $item->id,
            'transaction_item_name_snapshot' => 'Produk Snapshot',
            'temperature_snapshot' => 'ICED',
            'ingredient_id' => $ingredient->id,
            'stock_movement_id' => $outMovement->id,
            'quantity' => '1.250',
            'unit_snapshot' => 'gram',
        ]);

        // Ingredient names may be edited after a sale; the usage snapshot
        // must retain the original name and unit for historical reporting.
        $ingredient->update(['name' => 'Gula Refund Renamed']);

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Pelanggan meminta pengembalian dana.',
            ]);

        $response->assertCreated();

        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '10.000',
            'unit' => 'gram',
            'name' => 'Gula Refund Renamed',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'ingredient_id' => $ingredient->id,
            'type' => 'IN',
            'quantity' => '1.250',
            'stock_before' => '8.750',
            'stock_after' => '10.000',
        ]);
        $this->assertDatabaseHas('transaction_ingredient_restorations', [
            'usage_id' => $usage->id,
            'quantity' => '1.250',
            'unit_snapshot' => 'gram',
        ]);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'COMPLETED',
            'payment_status' => 'REFUNDED',
        ]);
        $this->assertDatabaseCount('transaction_inventory_restorations', 1);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_refund_without_usage_records_zero_restoration_decision(): void
    {
        $cashier = $this->createCashier('refund-zero-restore@example.com');
        $transaction = $this->createPaidTransaction($cashier);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Tidak ada bahan baku yang digunakan.',
            ])
            ->assertCreated();

        $this->assertDatabaseCount('transaction_inventory_restorations', 1);
        $this->assertDatabaseCount('transaction_ingredient_restorations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_refund_stock_overflow_rolls_back_refund_and_payment_state(): void
    {
        $cashier = $this->createCashier('refund-stock-overflow@example.com');
        $transaction = $this->createPaidTransaction(
            $cashier,
            orderStatus: 'COMPLETED'
        );

        $category = Category::create([
            'name' => 'Kategori Overflow',
            'slug' => 'kategori-overflow',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Produk Overflow',
            'slug' => 'produk-overflow',
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);
        $item = $transaction->items()->create([
            'product_id' => $product->id,
            'item_type' => 'CATALOG',
            'product_name_snapshot' => 'Produk Overflow',
            'unit_price' => 15000,
            'quantity' => 1,
            'subtotal' => 15000,
        ]);
        $ingredient = Ingredient::create([
            'name' => 'Stok Maksimum',
            'unit' => 'gram',
            'current_stock' => '99999999999.999',
            'minimum_stock' => '0.000',
            'is_active' => true,
        ]);
        $consumption = TransactionInventoryConsumption::create([
            'transaction_id' => $transaction->id,
            'recorded_by' => $cashier->id,
            'recorded_at' => now(),
        ]);
        $outMovement = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'user_id' => $cashier->id,
            'type' => 'OUT',
            'quantity' => '0.001',
            'stock_before' => '99999999999.999',
            'stock_after' => '99999999999.998',
            'reason' => 'Pemakaian test overflow',
            'movement_at' => now(),
        ]);
        TransactionIngredientUsage::create([
            'consumption_id' => $consumption->id,
            'transaction_item_id' => $item->id,
            'transaction_item_name_snapshot' => 'Produk Overflow',
            'temperature_snapshot' => null,
            'ingredient_id' => $ingredient->id,
            'stock_movement_id' => $outMovement->id,
            'quantity' => '0.001',
            'unit_snapshot' => 'gram',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Tes overflow stok refund.',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseCount('transaction_inventory_restorations', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
            'order_status' => 'COMPLETED',
        ]);
        $this->assertDatabaseHas('ingredients', [
            'id' => $ingredient->id,
            'current_stock' => '99999999999.999',
        ]);
        $this->assertDatabaseCount('stock_movements', 1);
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

    public function test_refund_requires_original_payment_record(): void
    {
        $cashier = $this->createCashier('refund-missing-payment@example.com');
        $transaction = $this->createPaidTransaction($cashier);
        $transaction->payment()->delete();

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Bukti pembayaran tidak tersedia.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseCount('transaction_inventory_restorations', 0);
    }

    public function test_refund_rejects_original_payment_amount_mismatch(): void
    {
        $cashier = $this->createCashier('refund-payment-mismatch@example.com');
        $transaction = $this->createPaidTransaction($cashier);
        $transaction->payment()->update(['amount' => 14999]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transaction->id}/refund", [
                'reason' => 'Nominal bukti pembayaran tidak sesuai.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseCount('refunds', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseCount('transaction_inventory_restorations', 0);
    }

}
