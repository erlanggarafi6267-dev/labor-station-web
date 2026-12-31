<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentAndPayoutBoundaryTest extends TestCase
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

        $this->owner = User::create([
            'name' => 'Payment Boundary Owner',
            'email' => 'payment-boundary-owner@example.test',
            'password' => 'Strong-Payment-Password-2026!',
            'role_id' => $role->id,
        ]);

        Sanctum::actingAs($this->owner);
    }

    private function transaction(
        string $channel = 'OFFLINE',
        string $paymentStatus = 'UNPAID',
        string $orderStatus = 'NEW',
        string $payoutStatus = 'PENDING',
        int $total = 10000
    ): Transaction {
        return Transaction::create([
            'invoice_number' => 'LS-PAY-BOUNDARY-' . bin2hex(random_bytes(6)),
            'user_id' => $this->owner->id,
            'customer_name' => 'Payment Boundary',
            'sales_channel' => $channel,
            'order_status' => $orderStatus,
            'payment_status' => $paymentStatus,
            'subtotal' => $total,
            'discount' => 0,
            'total' => $total,
            'payout_status' => $channel === 'GRABFOOD' ? $payoutStatus : null,
        ]);
    }

    public function test_offline_transaction_rejects_grab_platform_payment_method(): void
    {
        $transaction = $this->transaction();

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'GRAB_PLATFORM',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('method');

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'PAYMENT_RECORDED',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_grabfood_transaction_rejects_offline_payment_method(): void
    {
        $transaction = $this->transaction(channel: 'GRABFOOD');

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'CASH',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('method');

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
        ]);
    }

    public function test_cancelled_transaction_cannot_be_paid(): void
    {
        $transaction = $this->transaction(
            orderStatus: 'CANCELLED'
        );

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'CASH',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('transaction');

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'CANCELLED',
            'payment_status' => 'UNPAID',
        ]);
    }

    public function test_zero_value_transaction_cannot_be_paid(): void
    {
        $transaction = $this->transaction(total: 0);

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'CASH',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
            'total' => 0,
        ]);
    }

    public function test_payout_rejects_offline_or_unpaid_transactions_without_mutation(): void
    {
        $offline = $this->transaction(
            channel: 'OFFLINE',
            paymentStatus: 'PAID'
        );

        $this->postJson("/api/transactions/{$offline->id}/payout", [
            'platform_deduction' => 1000,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('transaction');

        $unpaidGrabFood = $this->transaction(
            channel: 'GRABFOOD',
            paymentStatus: 'UNPAID'
        );

        $this->postJson("/api/transactions/{$unpaidGrabFood->id}/payout", [
            'platform_deduction' => 1000,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseHas('transactions', [
            'id' => $offline->id,
            'payout_status' => null,
            'platform_deduction' => null,
            'net_payout' => null,
        ]);
        $this->assertDatabaseHas('transactions', [
            'id' => $unpaidGrabFood->id,
            'payout_status' => 'PENDING',
            'platform_deduction' => null,
            'net_payout' => null,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'GRABFOOD_PAYOUT_RECORDED',
        ]);
    }

    public function test_payout_rejects_deduction_above_transaction_total(): void
    {
        $transaction = $this->transaction(
            channel: 'GRABFOOD',
            paymentStatus: 'PAID'
        );

        $this->postJson("/api/transactions/{$transaction->id}/payout", [
            'platform_deduction' => 10001,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('platform_deduction');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payout_status' => 'PENDING',
            'platform_deduction' => null,
            'net_payout' => null,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'GRABFOOD_PAYOUT_RECORDED',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_paid_out_transaction_cannot_be_paid_out_twice(): void
    {
        $transaction = $this->transaction(
            channel: 'GRABFOOD',
            paymentStatus: 'PAID'
        );

        $this->postJson("/api/transactions/{$transaction->id}/payout", [
            'platform_deduction' => 1500,
        ])->assertOk()
            ->assertJsonPath('data.payout_status', 'PAID_OUT')
            ->assertJsonPath('data.net_payout', 8500);

        $this->postJson("/api/transactions/{$transaction->id}/payout", [
            'platform_deduction' => 2500,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payout');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payout_status' => 'PAID_OUT',
            'platform_deduction' => 1500,
            'net_payout' => 8500,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'GRABFOOD_PAYOUT_RECORDED',
            'entity_id' => $transaction->id,
            'metadata->platform_deduction' => 1500,
            'metadata->net_payout' => 8500,
        ]);
        $this->assertSame(
            1,
            \App\Models\AuditLog::query()
                ->where('action', 'GRABFOOD_PAYOUT_RECORDED')
                ->where('entity_id', $transaction->id)
                ->count()
        );
    }
}
