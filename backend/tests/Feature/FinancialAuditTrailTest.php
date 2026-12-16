<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinancialAuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private function authenticateOwner(): User
    {
        $role = Role::create([
            'name' => 'Owner',
            'slug' => 'owner',
        ]);

        $user = User::create([
            'name' => 'Audit Test Owner',
            'email' => 'audit-owner@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);

        Sanctum::actingAs($user);

        return $user;
    }

    private function createTransaction(array $overrides = []): Transaction
    {
        return Transaction::create(array_merge([
            'invoice_number' => 'LS-AUDIT-' . uniqid(),
            'user_id' => User::query()->firstOrFail()->id,
            'customer_name' => 'Audit Test',
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 10000,
            'discount' => 0,
            'total' => 10000,
            'notes' => null,
        ], $overrides));
    }

    public function test_payment_and_its_audit_record_are_created_together(): void
    {
        $this->authenticateOwner();
        $transaction = $this->createTransaction();

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'CASH',
        ])->assertCreated();

        $this->assertDatabaseHas('payments', [
            'transaction_id' => $transaction->id,
            'method' => 'CASH',
            'amount' => 10000,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'PAYMENT_RECORDED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_order_status_change_writes_audit_record(): void
    {
        $this->authenticateOwner();
        $transaction = $this->createTransaction();

        $this->patchJson("/api/transactions/{$transaction->id}/status", [
            'order_status' => 'PREPARING',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'ORDER_STATUS_CHANGED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
            'metadata->from' => 'NEW',
            'metadata->to' => 'PREPARING',
        ]);
    }

    public function test_grabfood_payout_writes_audit_record_with_amount_breakdown(): void
    {
        $this->authenticateOwner();
        $transaction = $this->createTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $this->postJson("/api/transactions/{$transaction->id}/payout", [
            'platform_deduction' => 1500,
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'GRABFOOD_PAYOUT_RECORDED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
            'metadata->gross_amount' => 10000,
            'metadata->platform_deduction' => 1500,
            'metadata->net_payout' => 8500,
        ]);
    }
}
