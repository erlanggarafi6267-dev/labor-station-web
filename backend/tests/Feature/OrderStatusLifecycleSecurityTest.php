<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderStatusLifecycleSecurityTest extends TestCase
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
            'invoice_number' => 'LS-STATUS-' . uniqid(),
            'user_id' => $this->owner->id,
            'sales_channel' => 'OFFLINE',
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
            'subtotal' => 25000,
            'discount' => 0,
            'total' => 25000,
        ], $overrides));
    }

    public function test_valid_order_transition_is_atomic_with_audit_log(): void
    {
        $transaction = $this->makeTransaction();

        $this->actingAs($this->owner, 'sanctum')
            ->patchJson('/api/transactions/' . $transaction->id . '/status', [
                'order_status' => 'PREPARING',
            ])
            ->assertOk()
            ->assertJsonPath('data.order_status', 'PREPARING');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'PREPARING',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->owner->id,
            'action' => 'UPDATE_ORDER_STATUS',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
        ]);

        $audit = AuditLog::query()
            ->where('action', 'UPDATE_ORDER_STATUS')
            ->where('entity_id', $transaction->id)
            ->firstOrFail();

        $this->assertSame('NEW', $audit->metadata['before']);
        $this->assertSame('PREPARING', $audit->metadata['after']);
    }

    public function test_invalid_transition_does_not_mutate_transaction_or_create_audit(): void
    {
        $transaction = $this->makeTransaction();

        $this->actingAs($this->owner, 'sanctum')
            ->patchJson('/api/transactions/' . $transaction->id . '/status', [
                'order_status' => 'COMPLETED',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_ORDER_STATUS',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_paid_transaction_cannot_be_cancelled_without_refund_workflow(): void
    {
        $transaction = $this->makeTransaction([
            'payment_status' => 'PAID',
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->patchJson('/api/transactions/' . $transaction->id . '/status', [
                'order_status' => 'CANCELLED',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'NEW',
            'payment_status' => 'PAID',
            'cancelled_at' => null,
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_ORDER_STATUS',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_completed_transition_records_completion_timestamp(): void
    {
        $transaction = $this->makeTransaction([
            'order_status' => 'READY',
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->patchJson('/api/transactions/' . $transaction->id . '/status', [
                'order_status' => 'COMPLETED',
            ])
            ->assertOk()
            ->assertJsonPath('data.order_status', 'COMPLETED');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'COMPLETED',
        ]);

        $this->assertNotNull($transaction->fresh()->completed_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'UPDATE_ORDER_STATUS',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_terminal_order_status_cannot_be_reopened(): void
    {
        $transaction = $this->makeTransaction([
            'order_status' => 'COMPLETED',
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->patchJson('/api/transactions/' . $transaction->id . '/status', [
                'order_status' => 'PREPARING',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'COMPLETED',
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'UPDATE_ORDER_STATUS',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_order_status_response_exposes_only_allowlisted_fields(): void
    {
        $transaction = $this->makeTransaction([
            'payment_status' => 'PAID',
        ]);

        Payment::create([
            'transaction_id' => $transaction->id,
            'verified_by' => $this->owner->id,
            'method' => 'CASH',
            'amount' => 25000,
            'reference_number' => 'INTERNAL-REF-123',
            'paid_at' => now(),
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->patchJson('/api/transactions/' . $transaction->id . '/status', [
                'order_status' => 'PREPARING',
            ])
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->owner->id)
            ->assertJsonPath('data.payment.method', 'CASH')
            ->assertJsonMissingPath('data.user_id')
            ->assertJsonMissingPath('data.payment.verified_by')
            ->assertJsonMissingPath('data.payment.transaction_id');
    }

}
