<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class FinancialActionAuditTest extends TestCase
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

        $this->owner = User::factory()->create([
            'role_id' => $role->id,
        ]);
    }

    private function makeTransaction(array $overrides = []): Transaction
    {
        return Transaction::create(array_merge([
            'invoice_number' => 'LS-' . uniqid(),
            'user_id' => $this->owner->id,
            'customer_name' => null,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 20000,
            'discount' => 0,
            'total' => 20000,
            'notes' => null,
        ], $overrides));
    }

    public function test_payment_confirmation_writes_audit_log_atomically(): void
    {
        $transaction = $this->makeTransaction();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payment', [
                'method' => 'CASH',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);

        $this->assertDatabaseHas('payments', [
            'transaction_id' => $transaction->id,
            'method' => 'CASH',
            'amount' => 20000,
        ]);

        $audit = AuditLog::query()
            ->where('action', 'RECORD_PAYMENT')
            ->where('entity_id', $transaction->id)
            ->firstOrFail();

        $this->assertSame($this->owner->id, $audit->user_id);
        $this->assertSame('UNPAID', $audit->metadata['payment_status_before']);
        $this->assertSame('PAID', $audit->metadata['payment_status_after']);
    }


    public function test_owner_audit_search_uses_database_portable_case_insensitive_matching(): void
    {
        AuditLog::create([
            'user_id' => $this->owner->id,
            'action' => 'RECORD_PAYMENT',
            'entity_type' => 'TRANSACTION',
            'entity_id' => 42,
            'metadata' => ['method' => 'CASH'],
            'created_at' => now(),
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/owner/audit-logs?search=record_payment')
            ->assertOk()
            ->assertJsonPath('data.data.0.action', 'RECORD_PAYMENT');
    }


    public function test_cancelled_transaction_cannot_receive_payment(): void
    {
        $transaction = $this->makeTransaction([
            'order_status' => 'CANCELLED',
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payment', [
                'method' => 'CASH',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('transaction');

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'RECORD_PAYMENT',
            'entity_id' => $transaction->id,
        ]);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'UNPAID',
        ]);
    }

    public function test_duplicate_payment_confirmation_is_rejected_without_duplicate_audit(): void
    {
        $transaction = $this->makeTransaction();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payment', [
                'method' => 'CASH',
            ])
            ->assertCreated();

        $this->postJson('/api/transactions/' . $transaction->id . '/payment', [
            'method' => 'CASH',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
    }

    public function test_grabfood_payout_writes_audit_log_atomically(): void
    {
        $transaction = $this->makeTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $transaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => $transaction->total,
            'paid_at' => now(),
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payout', [
                'platform_deduction' => 2000,
            ])
            ->assertOk();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'platform_deduction' => 2000,
            'net_payout' => 18000,
            'payout_status' => 'PAID_OUT',
        ]);

        $audit = AuditLog::query()
            ->where('action', 'RECORD_GRABFOOD_PAYOUT')
            ->where('entity_id', $transaction->id)
            ->firstOrFail();

        $this->assertSame($this->owner->id, $audit->user_id);
        $this->assertSame(2000, $audit->metadata['platform_deduction']);
        $this->assertSame(18000, $audit->metadata['net_payout']);
    }

    public function test_duplicate_grabfood_payout_is_rejected_without_duplicate_audit(): void
    {
        $transaction = $this->makeTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $transaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => $transaction->total,
            'paid_at' => now(),
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payout', [
                'platform_deduction' => 2000,
            ])
            ->assertOk();

        $this->postJson('/api/transactions/' . $transaction->id . '/payout', [
            'platform_deduction' => 2000,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payout');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'platform_deduction' => 2000,
            'net_payout' => 18000,
            'payout_status' => 'PAID_OUT',
        ]);

        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', 'RECORD_GRABFOOD_PAYOUT')
                ->where('entity_id', $transaction->id)
                ->count()
        );
    }

    public function test_grabfood_payout_rejects_deduction_above_transaction_total(): void
    {
        $transaction = $this->makeTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $transaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => $transaction->total,
            'paid_at' => now(),
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payout', [
                'platform_deduction' => 20001,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('platform_deduction');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payout_status' => 'PENDING',
            'platform_deduction' => null,
            'net_payout' => null,
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'RECORD_GRABFOOD_PAYOUT',
            'entity_id' => $transaction->id,
        ]);
    }


    public function test_grabfood_payout_requires_a_matching_payment_record(): void
    {
        $transaction = $this->makeTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payout', [
                'platform_deduction' => 2000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payout_status' => 'PENDING',
            'platform_deduction' => null,
            'net_payout' => null,
        ]);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_grabfood_payout_rejects_payment_amount_that_differs_from_order_total(): void
    {
        $transaction = $this->makeTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $transaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => $transaction->total - 1,
            'paid_at' => now(),
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payout', [
                'platform_deduction' => 2000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payout_status' => 'PENDING',
            'platform_deduction' => null,
            'net_payout' => null,
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }


    public function test_grabfood_payout_rejects_future_payout_dates(): void
    {
        $transaction = $this->makeTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $transaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => $transaction->total,
            'paid_at' => now(),
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payout', [
                'platform_deduction' => 2000,
                'payout_date' => now()->addDay()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payout_date');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payout_status' => 'PENDING',
            'platform_deduction' => null,
            'net_payout' => null,
        ]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }


    public function test_grabfood_payout_requires_a_payment_timestamp(): void
    {
        $transaction = $this->makeTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $transaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => $transaction->total,
            'paid_at' => null,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payout', [
                'platform_deduction' => 2000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payout_status' => 'PENDING',
            'platform_deduction' => null,
            'net_payout' => null,
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_grabfood_payout_date_cannot_precede_payment_timestamp_on_same_day(): void
    {
        $paymentAt = Carbon::parse('2026-12-10 12:00:00');
        $this->travelTo($paymentAt->copy()->addHour());

        $transaction = $this->makeTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $transaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => $transaction->total,
            'paid_at' => $paymentAt,
        ]);

        try {
            $this->actingAs($this->owner, 'sanctum')
                ->postJson('/api/transactions/' . $transaction->id . '/payout', [
                    'platform_deduction' => 2000,
                    'payout_date' => $paymentAt->copy()->subMinute()->toDateTimeString(),
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('payout_date');

            $this->assertDatabaseHas('transactions', [
                'id' => $transaction->id,
                'payout_status' => 'PENDING',
                'platform_deduction' => null,
                'net_payout' => null,
            ]);
            $this->assertDatabaseCount('audit_logs', 0);
        } finally {
            $this->travelBack();
        }
    }


    public function test_payment_response_excludes_internal_payment_and_user_fields(): void
    {
        $transaction = $this->makeTransaction();

        $response = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payment', [
                'method' => 'CASH',
                'reference_number' => 'CASH-REF-01',
            ])
            ->assertCreated()
            ->assertJsonPath('data.payment.method', 'CASH')
            ->assertJsonPath('data.user.id', $this->owner->id);

        $response->assertJsonMissingPath('data.payment.verified_by')
            ->assertJsonMissingPath('data.user.email')
            ->assertJsonMissingPath('data.user.password')
            ->assertJsonMissingPath('data.user_id')
            ->assertJsonMissingPath('data.payment.transaction_id');
    }

    public function test_grabfood_payout_response_excludes_internal_payment_and_user_fields(): void
    {
        $transaction = $this->makeTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $transaction->payment()->create([
            'verified_by' => $this->owner->id,
            'method' => 'GRAB_PLATFORM',
            'amount' => $transaction->total,
            'reference_number' => 'GRAB-REF-01',
            'paid_at' => now(),
        ]);

        $response = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/transactions/' . $transaction->id . '/payout', [
                'platform_deduction' => 2000,
            ])
            ->assertOk()
            ->assertJsonPath('data.payout_status', 'PAID_OUT')
            ->assertJsonPath('data.payment.method', 'GRAB_PLATFORM');

        $response->assertJsonMissingPath('data.payment.verified_by')
            ->assertJsonMissingPath('data.user.email')
            ->assertJsonMissingPath('data.user.password')
            ->assertJsonMissingPath('data.user_id')
            ->assertJsonMissingPath('data.payment.transaction_id');
    }

}
