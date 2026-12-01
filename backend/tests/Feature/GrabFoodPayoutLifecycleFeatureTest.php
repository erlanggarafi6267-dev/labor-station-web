<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GrabFoodPayoutLifecycleFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_grabfood_order_can_be_paid_by_cashier_then_settled_by_owner(): void
    {
        $staffRole = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $cashier = User::create([
            'name' => 'GrabFood Cashier',
            'email' => 'grab-lifecycle-cashier@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $staffRole->id,
        ]);

        foreach (['transaction.create', 'transaction.payment'] as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => ucfirst(str_replace('.', ' ', $slug))]
            );
            $cashier->permissions()->attach($permission->id);
        }

        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $owner = User::create([
            'name' => 'Payout Owner',
            'email' => 'grab-lifecycle-owner@example.com',
            'password' => 'TestPassword2026!',
            'role_id' => $ownerRole->id,
        ]);

        // 1. Cashier creates a GrabFood transaction. The payout fields are
        // accounting data and must remain hidden from a non-owner response.
        $createResponse = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/transactions', [
                'customer_name' => 'Pelanggan GrabFood',
                'sales_channel' => 'GRABFOOD',
                'items' => [
                    [
                        'item_type' => 'MANUAL',
                        'name' => 'Paket Snack GrabFood',
                        'unit_price' => 50000,
                        'quantity' => 1,
                    ],
                ],
            ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.total', 50000)
            ->assertJsonPath('data.payment_status', 'UNPAID')
            ->assertJsonMissingPath('data.payout_status')
            ->assertJsonMissingPath('data.platform_deduction')
            ->assertJsonMissingPath('data.net_payout');

        $transactionId = $createResponse->json('data.id');
        $this->assertNotEmpty($transactionId);

        // 2. Cashier records the platform-confirmed payment, never CASH/QRIS.
        $paymentResponse = $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/transactions/{$transactionId}/payment", [
                'method' => 'GRAB_PLATFORM',
            ]);

        $paymentResponse->assertCreated()
            ->assertJsonPath('data.payment_status', 'PAID')
            ->assertJsonPath('data.payment.method', 'GRAB_PLATFORM')
            ->assertJsonPath('data.payment.amount', 50000)
            ->assertJsonMissingPath('data.platform_deduction')
            ->assertJsonMissingPath('data.net_payout')
            ->assertJsonMissingPath('data.payout_status');

        // 3. Only Owner records the later settlement and platform deduction.
        $payoutResponse = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/transactions/{$transactionId}/payout", [
                'platform_deduction' => 7000,
            ]);

        $payoutResponse->assertOk()
            ->assertJsonPath('data.platform_deduction', 7000)
            ->assertJsonPath('data.net_payout', 43000)
            ->assertJsonPath('data.payout_status', 'PAID_OUT');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'user_id' => $cashier->id,
            'sales_channel' => 'GRABFOOD',
            'subtotal' => 50000,
            'discount' => 0,
            'total' => 50000,
            'payment_status' => 'PAID',
            'payout_status' => 'PAID_OUT',
            'platform_deduction' => 7000,
            'net_payout' => 43000,
        ]);

        $this->assertDatabaseHas('payments', [
            'transaction_id' => $transactionId,
            'verified_by' => $cashier->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => 50000,
        ]);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transactionId,
            'item_type' => 'MANUAL',
            'product_name_snapshot' => 'Paket Snack GrabFood',
            'unit_price' => 50000,
            'quantity' => 1,
            'subtotal' => 50000,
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

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $owner->id,
            'action' => 'GRABFOOD_PAYOUT_RECORDED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transactionId,
        ]);
    }
}
