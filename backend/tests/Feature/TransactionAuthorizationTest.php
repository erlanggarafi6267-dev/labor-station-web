<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_without_transaction_permissions_cannot_read_or_mutate_transactions(): void
    {
        $ownerRole = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $staffRole = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);

        $owner = User::factory()->create([
            'role_id' => $ownerRole->id,
        ]);

        $staff = User::factory()->create([
            'role_id' => $staffRole->id,
        ]);

        $transaction = Transaction::create([
            'invoice_number' => 'LS-AUTH-' . uniqid(),
            'user_id' => $owner->id,
            'customer_name' => null,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 20000,
            'discount' => 0,
            'total' => 20000,
        ]);

        $payload = [
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Unauthorized item',
                'unit_price' => 10000,
                'quantity' => 1,
            ]],
        ];

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/transactions')
            ->assertForbidden();

        $this->getJson('/api/transactions/' . $transaction->id)
            ->assertForbidden();

        $this->withHeader(
            'Idempotency-Key',
            '123e4567-e89b-42d3-a456-426614174004'
        )->postJson('/api/transactions', $payload)
            ->assertForbidden();

        $this->postJson('/api/transactions/' . $transaction->id . '/payment', [
            'method' => 'CASH',
        ])->assertForbidden();

        $this->patchJson('/api/transactions/' . $transaction->id . '/status', [
            'order_status' => 'PREPARING',
        ])->assertForbidden();

        $this->postJson('/api/transactions/' . $transaction->id . '/payout', [
            'platform_deduction' => 1000,
        ])->assertForbidden();

        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('checkout_idempotency_keys', 0);
    }

    public function test_transaction_endpoints_reject_unauthenticated_requests(): void
    {
        $this->getJson('/api/transactions')->assertUnauthorized();

        $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'items' => [[
                'item_type' => 'MANUAL',
                'name' => 'Guest item',
                'unit_price' => 10000,
                'quantity' => 1,
            ]],
        ])->assertUnauthorized();
    }
}
