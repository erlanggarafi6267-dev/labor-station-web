<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpenseCategory;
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
        ])->assertCreated()
            ->assertJsonPath('data.id', $transaction->id)
            ->assertJsonPath('data.payment_status', 'PAID')
            ->assertJsonMissingPath('data.items')
            ->assertJsonMissingPath('data.payment')
            ->assertJsonMissingPath('data.user');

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
        ])->assertOk()
            ->assertJsonPath('data.id', $transaction->id)
            ->assertJsonPath('data.order_status', 'PREPARING')
            ->assertJsonMissingPath('data.items')
            ->assertJsonMissingPath('data.payment')
            ->assertJsonMissingPath('data.user');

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


    public function test_transaction_creation_writes_audit_record_within_the_creation_flow(): void
    {
        $this->authenticateOwner();

        $response = $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'customer_name' => 'Audit Test Customer',
            'items' => [
                [
                    'item_type' => 'MANUAL',
                    'name' => 'Manual Test Item',
                    'unit_price' => 5000,
                    'quantity' => 2,
                ],
            ],
        ])->assertCreated();

        $transactionId = $response->json('data.id');

        $this->assertDatabaseHas('transactions', [
            'id' => $transactionId,
            'total' => 10000,
        ]);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transactionId,
            'item_type' => 'MANUAL',
            'quantity' => 2,
            'subtotal' => 10000,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'TRANSACTION_CREATED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transactionId,
            'metadata->item_count' => 1,
            'metadata->total' => 10000,
        ]);
    }

    public function test_transaction_rejects_line_subtotal_overflow_before_persistence(): void
    {
        $this->authenticateOwner();

        $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'items' => [
                [
                    'item_type' => 'MANUAL',
                    'name' => 'Overflow Probe',
                    'unit_price' => 5000000000,
                    'quantity' => 2000000000,
                ],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'TRANSACTION_CREATED',
        ]);
    }

    private function createExpenseCategory(): ExpenseCategory
    {
        return ExpenseCategory::create([
            'name' => 'Operational',
            'slug' => 'operational',
            'description' => 'Operational costs',
            'is_active' => true,
        ]);
    }

    public function test_expense_creation_writes_audit_record_atomically(): void
    {
        $this->authenticateOwner();
        $category = $this->createExpenseCategory();

        $response = $this->postJson('/api/expenses', [
            'expense_category_id' => $category->id,
            'description' => 'Electricity',
            'amount' => 250000,
            'expense_date' => '2026-12-16',
        ])->assertCreated();

        $expenseId = $response->json('data.id');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'EXPENSE_CREATED',
            'entity_type' => 'EXPENSE',
            'entity_id' => $expenseId,
            'metadata->amount' => 250000,
        ]);
    }

    public function test_expense_update_writes_before_and_after_values(): void
    {
        $this->authenticateOwner();
        $category = $this->createExpenseCategory();
        $expense = Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => User::query()->firstOrFail()->id,
            'description' => 'Electricity',
            'amount' => 250000,
            'expense_date' => '2026-12-16',
        ]);

        $this->putJson("/api/expenses/{$expense->id}", [
            'amount' => 275000,
        ])->assertOk()
            ->assertJsonPath('data.id', $expense->id)
            ->assertJsonMissingPath('data.amount')
            ->assertJsonMissingPath('data.description')
            ->assertJsonMissingPath('data.category')
            ->assertJsonMissingPath('data.user');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'EXPENSE_UPDATED',
            'entity_type' => 'EXPENSE',
            'entity_id' => $expense->id,
            'metadata->before->amount' => 250000,
            'metadata->after->amount' => 275000,
        ]);
    }

    public function test_empty_expense_update_is_rejected_without_audit_record(): void
    {
        $this->authenticateOwner();
        $category = $this->createExpenseCategory();
        $expense = Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => User::query()->firstOrFail()->id,
            'description' => 'Unchanged expense',
            'amount' => 250000,
            'expense_date' => '2026-12-16',
        ]);

        $this->putJson("/api/expenses/{$expense->id}", [])
            ->assertUnprocessable();

        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'amount' => 250000,
            'description' => 'Unchanged expense',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'EXPENSE_UPDATED',
            'entity_id' => $expense->id,
        ]);
    }

    public function test_expense_update_permission_does_not_disclose_expense_read_fields(): void
    {
        $role = Role::create([
            'name' => 'Staff',
            'slug' => 'staff',
        ]);
        $user = User::create([
            'name' => 'Expense Update Only',
            'email' => 'expense-update-only@example.test',
            'password' => 'Strong-Test-Password-2026!',
            'role_id' => $role->id,
        ]);
        $permission = \App\Models\Permission::create([
            'name' => 'Update expense',
            'slug' => 'expense.update',
        ]);
        $user->permissions()->attach($permission->id, [
            'granted_by' => $user->id,
        ]);

        $category = $this->createExpenseCategory();
        $expense = Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $user->id,
            'description' => 'Restricted expense detail',
            'amount' => 250000,
            'expense_date' => '2026-12-16',
            'notes' => 'Confidential notes',
        ]);

        Sanctum::actingAs($user);

        $this->putJson("/api/expenses/{$expense->id}", [
            'amount' => 275000,
        ])->assertOk()
            ->assertJsonPath('data.id', $expense->id)
            ->assertJsonMissingPath('data.amount')
            ->assertJsonMissingPath('data.description')
            ->assertJsonMissingPath('data.notes')
            ->assertJsonMissingPath('data.category')
            ->assertJsonMissingPath('data.user');

        $this->getJson("/api/expenses/{$expense->id}")
            ->assertForbidden();
    }

    public function test_expense_deletion_keeps_audit_record_after_record_is_removed(): void
    {
        $this->authenticateOwner();
        $category = $this->createExpenseCategory();
        $expense = Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => User::query()->firstOrFail()->id,
            'description' => 'Electricity',
            'amount' => 250000,
            'expense_date' => '2026-12-16',
        ]);

        $this->deleteJson("/api/expenses/{$expense->id}")
            ->assertOk();

        $this->assertDatabaseMissing('expenses', ['id' => $expense->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'EXPENSE_DELETED',
            'entity_type' => 'EXPENSE',
            'entity_id' => $expense->id,
            'metadata->amount' => 250000,
        ]);
    }

    public function test_transaction_responses_expose_only_minimal_cashier_identity(): void
    {
        $user = $this->authenticateOwner();
        $transaction = $this->createTransaction();

        $this->getJson("/api/transactions/{$transaction->id}")
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.name', $user->name)
            ->assertJsonMissingPath('data.user.email')
            ->assertJsonMissingPath('data.user.role_id')
            ->assertJsonMissingPath('data.user.created_at');

        $this->getJson('/api/transactions')
            ->assertOk()
            ->assertJsonPath('data.data.0.user.id', $user->id)
            ->assertJsonPath('data.data.0.user.name', $user->name)
            ->assertJsonMissingPath('data.data.0.user.email')
            ->assertJsonMissingPath('data.data.0.user.role_id');
    }

    public function test_expense_responses_expose_only_minimal_cashier_identity(): void
    {
        $user = $this->authenticateOwner();
        $category = $this->createExpenseCategory();
        $expense = Expense::create([
            'expense_category_id' => $category->id,
            'user_id' => $user->id,
            'description' => 'Payload privacy test',
            'amount' => 125000,
            'expense_date' => '2026-12-17',
        ]);

        $this->getJson('/api/expenses')
            ->assertOk()
            ->assertJsonPath('data.data.0.user.id', $user->id)
            ->assertJsonPath('data.data.0.user.name', $user->name)
            ->assertJsonMissingPath('data.data.0.user.email')
            ->assertJsonMissingPath('data.data.0.user.role_id');

        $this->getJson("/api/expenses/{$expense->id}")
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.name', $user->name)
            ->assertJsonMissingPath('data.user.email')
            ->assertJsonMissingPath('data.user.role_id');
    }

    public function test_payment_cannot_be_recorded_twice_for_the_same_transaction(): void
    {
        $this->authenticateOwner();
        $transaction = $this->createTransaction();

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'CASH',
        ])->assertCreated();

        $this->postJson("/api/transactions/{$transaction->id}/payment", [
            'method' => 'CASH',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'PAYMENT_RECORDED',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_grabfood_payout_rejects_deduction_above_php_integer_limit(): void
    {
        $this->authenticateOwner();
        $transaction = $this->createTransaction([
            'sales_channel' => 'GRABFOOD',
            'payment_status' => 'PAID',
            'payout_status' => 'PENDING',
        ]);

        $tooLarge = (string) PHP_INT_MAX . '0';

        $this->postJson("/api/transactions/{$transaction->id}/payout", [
            'platform_deduction' => $tooLarge,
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

    public function test_transaction_rejects_oversized_item_array_before_processing_items(): void
    {
        $this->authenticateOwner();

        $items = array_fill(0, 101, [
            'item_type' => 'MANUAL',
            'name' => 'Oversized Request Item',
            'unit_price' => 1000,
            'quantity' => 1,
        ]);

        $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'items' => $items,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'TRANSACTION_CREATED',
        ]);
    }

    public function test_transaction_rejects_order_notes_longer_than_the_api_limit(): void
    {
        $this->authenticateOwner();

        $this->postJson('/api/transactions', [
            'sales_channel' => 'OFFLINE',
            'notes' => str_repeat('n', 2001),
            'items' => [
                [
                    'item_type' => 'MANUAL',
                    'name' => 'Notes Bound Item',
                    'unit_price' => 1000,
                    'quantity' => 1,
                ],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('notes');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'TRANSACTION_CREATED',
        ]);
    }

    public function test_expense_rejects_notes_longer_than_the_api_limit(): void
    {
        $this->authenticateOwner();
        $category = $this->createExpenseCategory();

        $this->postJson('/api/expenses', [
            'expense_category_id' => $category->id,
            'description' => 'Notes bound expense',
            'amount' => 25000,
            'expense_date' => '2026-12-21',
            'notes' => str_repeat('n', 2001),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('notes');

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'EXPENSE_CREATED',
        ]);
    }


    public function test_completing_order_persists_completion_timestamp_and_audit_atomically(): void
    {
        $this->authenticateOwner();
        $transaction = $this->createTransaction([
            'order_status' => 'READY',
        ]);

        $this->patchJson("/api/transactions/{$transaction->id}/status", [
            'order_status' => 'COMPLETED',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'COMPLETED');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'COMPLETED',
        ]);
        $this->assertNotNull($transaction->fresh()->completed_at);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'ORDER_STATUS_CHANGED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
            'metadata->from' => 'READY',
            'metadata->to' => 'COMPLETED',
        ]);
    }

    public function test_paid_transaction_cannot_be_cancelled_and_does_not_create_status_audit(): void
    {
        $this->authenticateOwner();
        $transaction = $this->createTransaction([
            'payment_status' => 'PAID',
            'order_status' => 'NEW',
        ]);

        $this->patchJson("/api/transactions/{$transaction->id}/status", [
            'order_status' => 'CANCELLED',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'payment_status' => 'PAID',
            'order_status' => 'NEW',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'ORDER_STATUS_CHANGED',
            'entity_id' => $transaction->id,
        ]);
    }

    public function test_terminal_order_status_cannot_be_reopened(): void
    {
        $this->authenticateOwner();
        $transaction = $this->createTransaction([
            'order_status' => 'COMPLETED',
        ]);

        $this->patchJson("/api/transactions/{$transaction->id}/status", [
            'order_status' => 'PREPARING',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_status' => 'COMPLETED',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'ORDER_STATUS_CHANGED',
            'entity_id' => $transaction->id,
        ]);
    }


    public function test_cancellation_persists_timestamp_and_audit_values(): void
    {
        $this->authenticateOwner();
        $transaction = $this->createTransaction([
            'order_status' => 'NEW',
            'payment_status' => 'UNPAID',
        ]);

        $this->patchJson("/api/transactions/{$transaction->id}/status", [
            'order_status' => 'CANCELLED',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'CANCELLED');

        $this->assertNotNull($transaction->fresh()->cancelled_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'ORDER_STATUS_CHANGED',
            'entity_type' => 'TRANSACTION',
            'entity_id' => $transaction->id,
            'metadata->from' => 'NEW',
            'metadata->to' => 'CANCELLED',
        ]);
    }

}
