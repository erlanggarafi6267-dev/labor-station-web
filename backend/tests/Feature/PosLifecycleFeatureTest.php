<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosLifecycleFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_can_complete_the_full_offline_pos_lifecycle(): void
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $cashier = User::create([
            'name' => 'Lifecycle Cashier',
            'email' => 'pos-lifecycle@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $role->id,
        ]);

        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Lifecycle Owner',
            'email' => 'pos-lifecycle-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);

        foreach ([
            'transaction.create',
            'transaction.payment',
            'transaction.status.update',
        ] as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => ucfirst(str_replace('.', ' ', $slug))]
            );
            $cashier->permissions()->attach($permission->id);
        }

        $category = Category::create([
            'name' => 'Minuman Lifecycle',
            'slug' => 'minuman-lifecycle',
            'description' => 'Kategori untuk pengujian lifecycle POS.',
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Kopi Susu Lifecycle',
            'slug' => 'kopi-susu-lifecycle',
            'sku' => 'POS-LIFECYCLE-001',
            'description' => 'Produk integrasi POS.',
            'temperature_options' => ['HOT', 'ICED'],
            'is_active' => true,
            'offline_status' => 'AVAILABLE',
            'grabfood_status' => 'UNAVAILABLE',
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel' => 'OFFLINE',
            'price' => 12000,
            'is_active' => true,
        ]);

        $this->actingAs($cashier, 'sanctum');

        // 1. Create a catalog order using the server-side channel price.
        $createResponse = $this->postJson('/api/transactions', [
            'customer_name' => 'Pelanggan Lifecycle',
            'sales_channel' => 'OFFLINE',
            'items' => [
                [
                    'item_type' => 'CATALOG',
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'temperature' => 'ICED',
                ],
            ],
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.total', 12000)
            ->assertJsonPath('data.payment_status', 'UNPAID')
            ->assertJsonPath('data.order_status', 'NEW');

        $transactionId = $createResponse->json('data.id');
        $this->assertNotEmpty($transactionId);

        // 2. Record cash payment and verify backend-calculated change.
        $this->postJson("/api/transactions/{$transactionId}/payment", [
            'method' => 'CASH',
            'cash_received' => 15000,
        ])->assertCreated()
            ->assertJsonPath('data.payment_status', 'PAID')
            ->assertJsonPath('data.payment.amount', 12000);
        // Cash tender/change are intentionally hidden from non-owner API
        // responses; verify the exact ledger values below instead.

        // 3. Follow the only permitted fulfillment transitions.
        $this->patchJson("/api/transactions/{$transactionId}/status", [
            'order_status' => 'PREPARING',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'PREPARING');

        $this->patchJson("/api/transactions/{$transactionId}/status", [
            'order_status' => 'READY',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'READY');

        $this->patchJson("/api/transactions/{$transactionId}/status", [
            'order_status' => 'COMPLETED',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'order_status' => 'READY',
            'payment_status' => 'PAID',
        ]);

        // Only the Owner can complete the order, atomically recording the
        // inventory decision. This transaction has no recipe snapshot, so
        // the Owner explicitly confirms zero usage.
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transactionId}/complete", [
                'usages' => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.order_status', 'COMPLETED')
            ->assertJsonPath('data.payment_status', 'PAID')
            ->assertJsonPath('data.usage_count', 0);

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'user_id' => $cashier->id,
            'sales_channel' => 'OFFLINE',
            'subtotal' => 12000,
            'discount' => 0,
            'total' => 12000,
            'payment_status' => 'PAID',
            'order_status' => 'COMPLETED',
        ]);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transactionId,
            'product_id' => $product->id,
            'item_type' => 'CATALOG',
            'temperature' => 'ICED',
            'unit_price' => 12000,
            'quantity' => 1,
            'subtotal' => 12000,
        ]);

        $this->assertDatabaseHas('payments', [
            'transaction_id' => $transactionId,
            'verified_by' => $cashier->id,
            'method' => 'CASH',
            'amount' => 12000,
            'cash_received' => 15000,
            'change_amount' => 3000,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $cashier->id,
            'action' => 'CREATE_TRANSACTION',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transactionId,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $cashier->id,
            'action' => 'TRANSACTION_PAYMENT_RECORDED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transactionId,
        ]);

        $this->assertSame(
            2,
            \DB::table('audit_logs')
                ->where('user_id', $cashier->id)
                ->where('action', 'UPDATE_TRANSACTION_STATUS')
                ->where('entity_id', $transactionId)
                ->count()
        );

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'TRANSACTION_INVENTORY_CONSUMED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transactionId,
        ]);
    }
}
